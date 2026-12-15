<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\EmployeeScheduleAssignment;
use App\Models\HolidayCalendarEntry;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Database\Eloquent\Builder;

/**
 * @phpstan-import-type ShiftInterval from ShiftPattern
 *
 * @phpstan-type PlannedSchedule array{work_date: string, assignment: EmployeeScheduleAssignment, day_type: string, is_rest_day: bool, holiday: HolidayCalendarEntry|null, interval: ShiftInterval|null}
 */
final readonly class ScheduleResolver
{
    public function __construct(private EmploymentHistory $employmentHistory) {}

    /** @return PlannedSchedule|null */
    public function forWorkDate(Employee $employee, string $workDate): ?array
    {
        $day = ShiftPattern::workDate($workDate);
        $assignment = $this->assignmentsNear($employee, $day, $day)->first();

        return $assignment === null ? null : $this->resolve($employee, $assignment, $day);
    }

    /**
     * Resolve the planned interval containing the instant, including its breaks.
     * Outside planned hours, use the civil date in the assigned shift's timezone.
     * If two local dates apply during a timezone handoff, use the later work date.
     *
     * @return PlannedSchedule|null
     */
    public function atInstant(Employee $employee, DateTimeInterface $instant): ?array
    {
        $date = DateTimeImmutable::createFromInterface($instant)->setTimezone(new DateTimeZone(ShiftPattern::DefaultTimezone));
        $day = ShiftPattern::workDate($date->format('Y-m-d'));
        $start = $day->modify('-3 days');
        $end = $day->modify('+3 days');
        $assignments = $this->assignmentsNear($employee, $start, $end)->get();
        $fallback = null;

        for ($candidate = $start; $candidate <= $end; $candidate = $candidate->modify('+1 day')) {
            $assignment = $assignments->first(fn (EmployeeScheduleAssignment $record): bool => $this->covers($record, $candidate));
            if ($assignment === null) {
                continue;
            }
            $interval = $assignment->workShift->pattern()->interval($candidate);
            if ($interval !== null && $interval['start'] <= $instant && $instant < $interval['end']) {
                return $this->resolve($employee, $assignment, $candidate);
            }
            $localDate = $date->setTimezone(new DateTimeZone($assignment->workShift->timezone))->format('Y-m-d');
            if ($localDate === $candidate->format('Y-m-d')) {
                $fallback = [$assignment, $candidate];
            }
        }

        return $fallback === null ? null : $this->resolve($employee, ...$fallback);
    }

    /**
     * Use the historical worksite on the same attributed work date. A worksite
     * holiday takes precedence on that date, with company-wide fallback.
     */
    public function holidayForWorkDate(Employee $employee, string $workDate): ?HolidayCalendarEntry
    {
        abort_unless($employee->company_id === Company::current()->id, 404);

        $employment = $this->employmentHistory->assignmentAt($employee, $workDate);
        $worksite = $employment !== null ? $employment->worksite_id : $employee->worksite_id;
        $entries = HolidayCalendarEntry::query()->where('company_id', $employee->company_id)
            ->where('date', $workDate)->where('is_active', true);

        if ($worksite !== null) {
            $local = (clone $entries)->where('worksite_id', $worksite)->first();
            if ($local !== null) {
                return $local;
            }
        }

        return $entries->whereNull('worksite_id')->first();
    }

    /** @return PlannedSchedule */
    private function resolve(Employee $employee, EmployeeScheduleAssignment $assignment, DateTimeImmutable $day): array
    {
        $workDate = $day->format('Y-m-d');
        $pattern = $assignment->workShift->pattern();
        $isRestDay = $pattern->isRestDay($day);
        $holiday = $this->holidayForWorkDate($employee, $workDate);
        $type = match (true) {
            $isRestDay && $holiday !== null => match ($assignment->workShift->holiday_rest_day) {
                'holiday' => 'holiday',
                'rest_day' => 'rest_day',
                default => 'holiday_and_rest_day',
            },
            $holiday !== null => 'holiday',
            $isRestDay => 'rest_day',
            default => 'working_day',
        };

        return [
            'work_date' => $workDate,
            'assignment' => $assignment,
            'day_type' => $type,
            'is_rest_day' => $isRestDay,
            'holiday' => $holiday,
            'interval' => $pattern->interval($day),
        ];
    }

    /** @return Builder<EmployeeScheduleAssignment> */
    private function assignmentsNear(Employee $employee, DateTimeImmutable $start, DateTimeImmutable $end): Builder
    {
        abort_unless($employee->company_id === Company::current()->id, 404);

        return EmployeeScheduleAssignment::query()->where('employee_id', $employee->id)
            ->whereHas('workShift', fn ($query) => $query->where('company_id', $employee->company_id))
            ->with('workShift')
            ->where('effective_from', '<=', $end->format('Y-m-d'))
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhere('effective_until', '>', $start->format('Y-m-d')))
            ->orderBy('effective_from');
    }

    private function covers(EmployeeScheduleAssignment $assignment, DateTimeImmutable $date): bool
    {
        $civilDate = $date->format('Y-m-d');

        return $assignment->effective_from->toDateString() <= $civilDate
            && ($assignment->effective_until === null || $assignment->effective_until->toDateString() > $civilDate);
    }
}
