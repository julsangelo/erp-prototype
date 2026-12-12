<?php

namespace App\Support;

use App\Models\Employee;
use App\Models\LeaveRequest;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

/**
 * @phpstan-import-type Interval from DailyTimeSummary
 * @phpstan-import-type Summary from DailyTimeSummary
 *
 * @phpstan-type PunchSource array{id: int, fingerprint: string, correction_id: int|null, latest_correction_id: int|null, latest_decision: string|null}
 * @phpstan-type Input array{summary: Summary, blockers: list<string>, sources: array{punches: list<PunchSource>, timezone: string, ...}, exceptions: list<array{id: int, reason: string, proposal?: array{clock_in_at: string, clock_out_at: string, reason: string}}>}
 */
final readonly class TimekeepingSources
{
    public function __construct(private ScheduleResolver $schedules, private DailyTimeSummary $calculator) {}

    public function workDate(Employee $employee, string $fallback, string $clockIn, ?string $clockOut): string
    {
        $start = $this->utc($clockIn);
        $schedule = $this->schedules->atInstant($employee, $start);
        $interval = $schedule['interval'] ?? null;
        if ($interval !== null && $interval['start'] <= $start && $start < $interval['end']) {
            return $schedule['work_date'];
        }

        $end = $clockOut === null ? $start : $this->utc($clockOut);
        $day = ShiftPattern::workDate($schedule['work_date'] ?? $fallback);
        $winningDate = $schedule['work_date'] ?? $fallback;
        $longest = 0;
        for ($candidate = $day->modify('-2 days'); $candidate <= $day->modify('+2 days'); $candidate = $candidate->modify('+1 day')) {
            $date = $candidate->format('Y-m-d');
            $interval = $this->schedules->forWorkDate($employee, $date)['interval'] ?? null;
            if ($interval === null) {
                continue;
            }
            $overlap = min($end->getTimestamp(), $interval['end']->getTimestamp()) - max($start->getTimestamp(), $interval['start']->getTimestamp());
            if ($overlap > $longest) {
                $winningDate = $date;
                $longest = $overlap;
            }
        }

        return $winningDate;
    }

    /** @return Input */
    public function forDay(Employee $employee, string $date, ?string $nightStart, ?string $nightEnd): array
    {
        $schedule = $this->schedules->forWorkDate($employee, $date);
        $interval = $schedule['interval'] ?? null;
        $planned = $interval === null || $schedule['day_type'] !== 'working_day'
            ? null
            : $this->interval($interval['start'], $interval['end']);
        $breaks = [];
        foreach ($interval['breaks'] ?? [] as $break) {
            $breaks[] = [...$this->interval($break['start'], $break['end']), 'paid' => $break['paid']];
        }

        $day = ShiftPattern::workDate($date);
        $punches = DB::table('attendance_punches')->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereBetween('work_date', [$day->modify('-2 days')->format('Y-m-d'), $day->modify('+2 days')->format('Y-m-d')])
            ->whereNotExists(fn ($query) => $query->from('timekeeping_locked_punches')->whereColumn(
                'timekeeping_locked_punches.attendance_punch_id', 'attendance_punches.id',
            ))
            ->orderBy('id')->get(['id', 'work_date', 'clock_in_at', 'clock_out_at', 'exception', 'fingerprint']);
        $corrections = DB::table('attendance_corrections')->whereIn('attendance_punch_id', $punches->pluck('id'))
            ->whereNull('adjustment_period_id')->orderByDesc('id')->get()->groupBy('attendance_punch_id');

        $worked = $punchSources = $exceptions = $blockers = [];
        if ($schedule === null) {
            $blockers[] = 'Missing effective schedule';
        }
        foreach ($punches as $punch) {
            $history = $corrections->get($punch->id, collect());
            $approved = $history->firstWhere('decision', 'approved');
            $latest = $history->first();
            $start = $approved->clock_in_at ?? $punch->clock_in_at;
            $end = $approved->clock_out_at ?? $punch->clock_out_at;
            if ($this->workDate($employee, $punch->work_date, $start, $end) !== $date) {
                continue;
            }

            $punchSources[] = [
                'id' => (int) $punch->id, 'fingerprint' => $punch->fingerprint,
                'correction_id' => $approved === null ? null : (int) $approved->id, 'latest_correction_id' => $latest === null ? null : (int) $latest->id,
                'latest_decision' => $latest?->decision,
            ];

            if ($latest !== null && $latest->decision === null) {
                $exceptions[] = [
                    'id' => (int) $punch->id, 'reason' => 'Correction awaiting decision',
                    'proposal' => [
                        'clock_in_at' => $latest->clock_in_at, 'clock_out_at' => $latest->clock_out_at, 'reason' => $latest->reason,
                    ],
                ];
            }
            if ($end === null || $this->utc($end) <= $this->utc($start) || ($punch->exception !== null && $approved === null)) {
                $exceptions[] = ['id' => (int) $punch->id, 'reason' => 'Invalid or incomplete punch'];

                continue;
            }
            $worked[] = $this->interval($this->utc($start), $this->utc($end));
        }
        if ($exceptions !== []) {
            $blockers[] = 'Unresolved attendance exceptions';
        }

        $leaves = LeaveRequest::query()->where('company_id', $employee->company_id)->where('employee_id', $employee->id)
            ->whereIn('status', [LeaveRequest::Submitted, LeaveRequest::Approved])
            ->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->with('leaveType')->orderBy('id')->get();
        $leave = $leaveSources = [];
        foreach ($leaves as $request) {
            $portion = $request->working_days[$date] ?? null;
            if ($portion === null) {
                continue;
            }

            $paid = $request->leaveType->isPaid();
            $leaveSources[] = ['id' => $request->id, 'revision' => $request->revision, 'status' => $request->status, 'portion' => $portion, 'paid' => $paid];
            if ($request->status === LeaveRequest::Submitted) {
                $blockers[] = 'Pending leave';
            } elseif ($planned !== null) {
                $split = $this->halfDayBoundary($planned, $breaks);
                $leave[] = [
                    'start' => $portion === 2 ? $split : $planned['start'],
                    'end' => $portion === 1 ? $split : $planned['end'],
                    'paid' => $paid,
                ];
            }
        }

        $zone = new DateTimeZone($schedule['assignment']->workShift->timezone ?? ShiftPattern::DefaultTimezone);
        $holidays = $night = [];
        if ($worked !== []) {
            $first = (new DateTimeImmutable('@'.min(array_column($worked, 'start'))))->setTimezone($zone)->setTime(0, 0);
            $last = max(array_column($worked, 'end'));
            for ($civil = $first->modify('-1 day'); $civil->getTimestamp() < $last; $civil = $civil->modify('+1 day')) {
                $next = $civil->modify('+1 day');
                $holiday = $this->schedules->holidayForWorkDate($employee, $civil->format('Y-m-d'));
                if ($holiday !== null) {
                    $holidays[] = [...$this->interval($civil, $next), 'id' => $holiday->id];
                }
                if ($nightStart !== null && $nightEnd !== null) {
                    $from = new DateTimeImmutable($civil->format('Y-m-d').' '.$nightStart, $zone);
                    $to = new DateTimeImmutable(($nightEnd < $nightStart ? $next : $civil)->format('Y-m-d').' '.$nightEnd, $zone);
                    $night[] = $this->interval($from, $to);
                }
            }
        }

        return [
            'summary' => $this->calculator->calculate($worked, $planned, $breaks, $leave, $holidays, $night),
            'blockers' => array_values(array_unique($blockers)),
            'exceptions' => $exceptions,
            'sources' => [
                'punches' => $punchSources, 'leave' => $leaveSources, 'holidays' => $holidays,
                'assignment_id' => $schedule['assignment']->id ?? null,
                'shift_id' => $schedule['assignment']->workShift->id ?? null,
                'planned' => $planned, 'breaks' => $breaks, 'night' => [$nightStart, $nightEnd],
                'attributed_holiday_id' => $schedule['holiday']->id ?? null,
                'timezone' => $zone->getName(),
            ],
        ];
    }

    private function utc(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    /** @return Interval */
    private function interval(DateTimeInterface $start, DateTimeInterface $end): array
    {
        return ['start' => $start->getTimestamp(), 'end' => $end->getTimestamp()];
    }

    /**
     * @param  Interval  $planned
     * @param  list<array{start: int, end: int, paid: bool}>  $breaks
     */
    private function halfDayBoundary(array $planned, array $breaks): int
    {
        $unpaid = array_filter($breaks, fn (array $break): bool => ! $break['paid']);
        $duration = $planned['end'] - $planned['start'];
        foreach ($unpaid as $break) {
            $duration -= $break['end'] - $break['start'];
        }

        $middle = $planned['start'] + intdiv($duration, 2);
        foreach ($unpaid as $break) {
            if ($middle > $break['start']) {
                $middle += $break['end'] - $break['start'];
            }
        }

        return $middle;
    }
}
