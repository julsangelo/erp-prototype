<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Employee;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

/** @phpstan-import-type Input from TimekeepingSources */
final readonly class Timekeeping
{
    public function __construct(private TimekeepingSources $sources, private EmploymentHistory $employment) {}

    public function days(Company $company): Builder
    {
        return DB::table('timekeeping_days')
            ->join('payroll_periods', 'payroll_periods.id', 'timekeeping_days.payroll_period_id')
            ->join('payroll_groups', 'payroll_groups.id', 'payroll_periods.payroll_group_id')
            ->join('employees', 'employees.id', 'timekeeping_days.employee_id')
            ->where('payroll_groups.company_id', $company->id)->where('employees.company_id', $company->id);
    }

    public function scopedDays(Company $company, User $user): Builder
    {
        $days = $this->days($company);
        if (! $user->can('hr.timekeeping.view')) {
            $team = $this->employment->teamRosterAt($company, $this->today(), $user->id)->whereColumn('assignment.manager_id', 'team_manager.id')->whereColumn('team_manager.id', '!=', 'employees.id')->select('employees.id');
            $days->where('timekeeping_days.assigned_user_id', $user->id)->whereIn('employees.id', $team);
        }

        return $days;
    }

    public function lockedPeriod(Employee $employee, string $date): ?int
    {
        $company = Company::current();
        abort_unless($employee->company_id === $company->id, 404);
        $assignment = $this->employment->assignmentAt($employee, $date);
        $groupId = $assignment === null ? $employee->payroll_group_id : $assignment->payroll_group_id;
        $group = PayrollGroup::query()->where('company_id', $company->id)->sharedLock()->find($groupId);
        $period = $group?->periods()->whereNotNull('locked_at')->where('cutoff_start', '<=', $date)
            ->where('cutoff_end', '>=', $date)->sharedLock()->first(['id']);
        if ($period !== null) {
            return $period->id;
        }

        $snapshotPeriod = $this->days($company)->where('employees.id', $employee->id)
            ->where('timekeeping_days.work_date', $date)->whereNotNull('payroll_periods.locked_at')
            ->sharedLock()->value('timekeeping_days.payroll_period_id');

        return $snapshotPeriod === null ? null : (int) $snapshotPeriod;
    }

    public function checkImportedPunch(Employee $employee, string $date, string $start, ?string $end): void
    {
        $workDate = $this->sources->workDate($employee, $date, $start, $end);
        if ($this->lockedPeriod($employee, $workDate) !== null) {
            throw ValidationException::withMessages(['batch' => 'This import includes a locked cutoff. Record a supplemental adjustment instead.']);
        }
    }

    /** @return array{revision: string, days: list<array<string, mixed>>, ready: bool, legacy?: bool} */
    public function checklist(PayrollGroup $group, PayrollPeriod $period): array
    {
        $this->ensurePeriod($group, $period);
        $snapshot = $period->getAttribute('timekeeping_snapshot');
        if ($snapshot !== null) {
            return json_decode($snapshot, true, flags: JSON_THROW_ON_ERROR);
        }

        if ($period->locked_at !== null) {
            return ['revision' => $this->digest([$period->id, $period->locked_at->toISOString()]), 'days' => [], 'ready' => false, 'legacy' => true];
        }

        $expected = $this->expectedDays($group, $period, $this->employees($group, Company::current())->get());
        $stored = $this->days(Company::current())->where('timekeeping_days.payroll_period_id', $period->id)
            ->get(['timekeeping_days.*', 'employees.employee_number', 'employees.display_name', 'employees.legal_name'])
            ->keyBy(fn (stdClass $row): string => $row->employee_id.'/'.$row->work_date);
        $rows = [];
        $ready = true;
        foreach ($expected as [$employee, $date]) {
            $row = $stored->get($employee->id.'/'.$date);
            [$input, $assignee, $revision] = $this->dayInput($employee, $date, $period);
            $current = $row !== null && hash_equals($row->source_revision, $revision);
            $data = [
                'employee_id' => $employee->id, 'employee_number' => $employee->employee_number,
                'name' => $employee->display_name ?? $employee->legal_name, 'work_date' => $date,
                'input' => $input, 'assigned_user_id' => $assignee, 'source_revision' => $revision,
                'approval' => $current ? $this->serializeDay($row) : null,
            ];
            if (! $current) {
                $data['blockers'] = [...$input['blockers'], 'Refresh the daily record', 'Time awaiting approval'];
                if ($assignee === null) {
                    $data['blockers'][] = 'No eligible direct manager';
                }
                if ($this->hasOvertime($input)) {
                    $data['blockers'][] = 'Overtime awaiting decision';
                }
            } else {
                $data['blockers'] = $data['approval']['blockers'];
            }
            $ready = $ready && $data['blockers'] === [];
            $rows[] = $data;
        }

        return [
            'revision' => $this->digest([$period->id, $period->cutoff_start->toDateString(), $period->cutoff_end->toDateString(),
                $period->pay_date->toDateString(), $period->getAttribute('night_starts_at'), $period->getAttribute('night_ends_at'), $rows]),
            'days' => $rows,
            'ready' => $ready,
        ];
    }

    public function prepare(PayrollGroup $group, PayrollPeriod $period, ?string $nightStart, ?string $nightEnd): void
    {
        $this->withinPeriod($group, $period, function (PayrollGroup $group, PayrollPeriod $period, iterable $employees) use ($nightStart, $nightEnd): void {
            $this->requireUnlocked($period);
            $period->setAttribute('night_starts_at', $nightStart);
            $period->setAttribute('night_ends_at', $nightEnd);
            $period->save();

            foreach ($this->expectedDays($group, $period, $employees) as [$employee, $date]) {
                $this->refreshDay($period, $employee, $date);
            }
        });
    }

    public function lock(PayrollGroup $group, PayrollPeriod $period, string $revision, int $actor): void
    {
        $this->withinPeriod($group, $period, function (PayrollGroup $group, PayrollPeriod $period) use ($revision, $actor): void {
            if ($period->locked_at !== null) {
                return;
            }

            $checklist = $this->checklist($group, $period);
            if (! hash_equals($checklist['revision'], $revision)) {
                throw ValidationException::withMessages(['revision' => 'Cutoff inputs changed. Review the current checklist before locking.']);
            }
            if (! $checklist['ready']) {
                throw ValidationException::withMessages(['revision' => 'Resolve all cutoff blockers before locking.']);
            }

            $punches = [];
            foreach ($checklist['days'] as $day) {
                foreach ($day['input']['sources']['punches'] as $source) {
                    $punches[$source['id']] = ['attendance_punch_id' => $source['id'], 'payroll_period_id' => $period->id];
                }
            }
            foreach (array_chunk($punches, 250) as $chunk) {
                DB::table('timekeeping_locked_punches')->insert($chunk);
            }

            $period->setAttribute('timekeeping_snapshot', $this->json($checklist));
            $period->setAttribute('timekeeping_locked_by', $actor);
            $period->locked_at = now();
            $period->save();
            ActivityLogger::record('hr.payroll.period.locked', $group, 'Payroll cutoff locked.', ['period_id' => $period->id]);
        });
    }

    public function decide(User $actor, int $day, int $revision, string $decision, ?int $punch, ?string $reason): void
    {
        $company = Company::current();
        $row = $this->scopedDays($company, $actor)->where('timekeeping_days.id', $day)
            ->first(['timekeeping_days.*', 'payroll_groups.id as group_id']);
        abort_if($row === null, 404);

        DB::transaction(function () use ($actor, $row, $company, $day, $revision, $decision, $punch, $reason): void {
            $employee = Employee::query()->forCompany($company)->whereKey((int) $row->employee_id)->lockForUpdate()->firstOrFail();
            $group = PayrollGroup::query()->where('company_id', $company->id)->whereKey((int) $row->group_id)->sharedLock()->firstOrFail();
            $period = $group->periods()->whereKey((int) $row->payroll_period_id)->firstOrFail();
            $this->requireUnlocked($period);
            $assignment = $this->employment->assignmentAt($employee, $row->work_date);
            $groupId = $assignment === null ? $employee->payroll_group_id : $assignment->payroll_group_id;
            abort_unless($groupId === $group->id && $row->work_date >= $period->cutoff_start->toDateString()
                && $row->work_date <= $period->cutoff_end->toDateString(), 404);
            $query = DB::table('timekeeping_days')->where('id', $day);
            $record = (clone $query)->lockForUpdate()->first();
            abort_if($record === null, 404);
            $manager = $this->manager($employee);
            abort_unless($manager === $actor->id && (int) $record->assigned_user_id === $actor->id && $employee->user_id !== $actor->id, 403);

            [$input, , $computedRevision] = $this->dayInput($employee, $record->work_date, $period);
            if ((int) $record->revision !== $revision || ! hash_equals($record->source_revision, $computedRevision)) {
                throw ValidationException::withMessages(['revision' => 'The daily inputs changed. Refresh and review the latest revision.']);
            }

            if ($punch !== null) {
                $reference = collect($input['sources']['punches'])->firstWhere('id', $punch);
                abort_if($reference === null, 404);
                $correction = DB::table('attendance_corrections')->where('id', $reference['latest_correction_id'])->whereNull('decision');
                $proposal = $correction->first(['clock_in_at', 'clock_out_at']);
                if ($proposal === null) {
                    throw ValidationException::withMessages(['decision' => 'There is no pending correction for this punch.']);
                }
                if ($decision === 'approved') {
                    $newDate = $this->sources->workDate($employee, $record->work_date, $proposal->clock_in_at, $proposal->clock_out_at);
                    if ($this->lockedPeriod($employee, $newDate) !== null) {
                        throw ValidationException::withMessages(['decision' => 'The corrected punch belongs to a locked cutoff.']);
                    }
                }
                $correction->update(['decision' => $decision, 'decided_by' => $actor->id, 'decided_at' => now(), 'decision_reason' => $reason]);
                $this->refreshDay($period, $employee, $record->work_date);

                return;
            }
            if ($input['blockers'] !== []) {
                throw ValidationException::withMessages(['decision' => 'Resolve the daily blockers before approving time or overtime.']);
            }
            if ($decision === 'approve_time') {
                if ($record->approved_at === null) {
                    $query->update([
                        'approved_at' => now(), 'approved_by' => $actor->id,
                        'approved_night_segments' => $this->json(array_values(array_filter(
                            $input['summary']['segments'], fn (array $segment): bool => $segment['night'] && ! $segment['overtime'],
                        ))),
                    ]);
                }

                return;
            }
            if (! $this->hasOvertime($input)) {
                throw ValidationException::withMessages(['decision' => 'There are no overtime segments awaiting decision.']);
            }
            if ($record->overtime_decision === $decision) {
                return;
            }
            if ($record->overtime_decision !== null) {
                throw ValidationException::withMessages(['decision' => 'Overtime for this revision has already been decided.']);
            }
            $query->update([
                'overtime_decision' => $decision, 'overtime_reason' => $reason,
                'overtime_decided_by' => $actor->id, 'overtime_decided_at' => now(),
                'approved_overtime_segments' => $this->json($decision === 'approved'
                    ? array_values(array_filter($input['summary']['segments'], fn (array $segment): bool => $segment['overtime']))
                    : []),
            ]);
        }, attempts: 3);
    }

    /** @return array<string, mixed> */
    public function serializeDay(stdClass $row): array
    {
        /** @var Input $input */
        $input = json_decode($row->input, true, flags: JSON_THROW_ON_ERROR);
        $blockers = $input['blockers'];
        if ($row->assigned_user_id === null) {
            $blockers[] = 'No eligible direct manager';
        }
        if ($row->approved_at === null) {
            $blockers[] = 'Time awaiting approval';
        }
        if ($row->overtime_decision === null && $this->hasOvertime($input)) {
            $blockers[] = 'Overtime awaiting decision';
        }

        return [
            'id' => (int) $row->id, 'revision' => (int) $row->revision, 'input' => [...$input, 'sources' => ['timezone' => $input['sources']['timezone']]],
            'work_date' => $row->work_date, 'employee_number' => $row->employee_number,
            'blockers' => $blockers, 'approved_at' => $row->approved_at, 'approved_by' => $row->approved_by,
            'overtime_decision' => $row->overtime_decision, 'overtime_reason' => $row->overtime_reason,
            'overtime_decided_by' => $row->overtime_decided_by, 'overtime_decided_at' => $row->overtime_decided_at,
            'approved_segments' => [
                ...json_decode($row->approved_night_segments ?? '[]', true, flags: JSON_THROW_ON_ERROR),
                ...json_decode($row->approved_overtime_segments ?? '[]', true, flags: JSON_THROW_ON_ERROR),
            ],
        ];
    }

    private function refreshDay(PayrollPeriod $period, Employee $employee, string $date): void
    {
        [$input, $assignee, $revision] = $this->dayInput($employee, $date, $period);
        $query = DB::table('timekeeping_days')->where('payroll_period_id', $period->id)
            ->where('employee_id', $employee->id)->where('work_date', $date);
        $old = $query->first();
        if ($old !== null && hash_equals($old->source_revision, $revision)) {
            return;
        }

        $values = [
            'source_revision' => $revision, 'revision' => ($old->revision ?? 0) + 1, 'input' => $this->json($input),
            'assigned_user_id' => $assignee, 'approved_at' => null, 'approved_by' => null,
            'overtime_decision' => null, 'overtime_reason' => null, 'overtime_decided_by' => null, 'overtime_decided_at' => null,
            'approved_night_segments' => null, 'approved_overtime_segments' => null,
        ];
        if ($old === null) {
            DB::table('timekeeping_days')->insert([
                ...$values, 'work_date' => $date, 'employee_id' => $employee->id, 'payroll_period_id' => $period->id,
            ]);

            return;
        }

        $history = json_decode($old->previous_revisions ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        unset($old->previous_revisions);
        $history[] = $old;
        $query->update([...$values, 'previous_revisions' => $this->json($history)]);
    }

    private function today(): string
    {
        return now(ShiftPattern::DefaultTimezone)->toDateString();
    }

    private function manager(Employee $employee): ?int
    {
        $company = Company::current();
        $managerId = $this->employment->assignmentAt($employee, $this->today())?->manager_id;
        $manager = $managerId === null ? null : Employee::query()->forCompany($company)->where('status', Employee::ACTIVE)->find($managerId);
        if ($manager?->user_id === null || $manager->user_id === $employee->user_id) {
            return null;
        }
        $user = User::query()->find($manager->user_id);

        return $user !== null && $user->can('hr.timekeeping.approve') && $user->canAny(['hr.timekeeping.view', 'hr.employees.team.view']) ? $user->id : null;
    }

    /** @return array{Input, int|null, string} */
    private function dayInput(Employee $employee, string $date, PayrollPeriod $period): array
    {
        $start = $period->getAttribute('night_starts_at');
        $end = $period->getAttribute('night_ends_at');
        $input = $this->sources->forDay($employee, $date, $start === null ? null : substr($start, 0, 5), $end === null ? null : substr($end, 0, 5));
        $manager = $this->manager($employee);

        return [$input, $manager, $this->digest([$input, $manager])];
    }

    /** @param Input $input */
    private function hasOvertime(array $input): bool
    {
        return in_array(true, array_column($input['summary']['segments'], 'overtime'), true);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Employee> */
    /** @return iterable<array{Employee, string}> */
    public function payrollDates(PayrollGroup $group, PayrollPeriod $period): iterable
    {
        $this->ensurePeriod($group, $period);

        return $this->expectedDays($group, $period, $this->employees($group, Company::current())->get());
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Employee> */
    private function employees(PayrollGroup $group, Company $company): \Illuminate\Database\Eloquent\Builder
    {
        return Employee::query()->forCompany($company)->where('status', '!=', Employee::DRAFT)
            ->where(fn ($query) => $query->where('payroll_group_id', $group->id)
                ->orWhereHas('employmentAssignments', fn ($history) => $history->where('payroll_group_id', $group->id)))
            ->orderBy('id');
    }

    /** @param iterable<Employee> $employees
     * @return iterable<array{Employee, string}>
     */
    private function expectedDays(PayrollGroup $group, PayrollPeriod $period, iterable $employees): iterable
    {
        $end = $period->cutoff_end->toDateString();
        foreach ($employees as $employee) {
            $start = max($period->cutoff_start->toDateString(), $employee->hire_date?->toDateString() ?? '');
            for ($day = ShiftPattern::workDate($start); $day->format('Y-m-d') <= $end; $day = $day->modify('+1 day')) {
                $date = $day->format('Y-m-d');
                $assignment = $this->employment->assignmentAt($employee, $date);
                $groupId = $assignment === null ? $employee->payroll_group_id : $assignment->payroll_group_id;
                if ($groupId === $group->id) {
                    yield [$employee, $date];
                }
            }
        }
    }

    private function ensurePeriod(PayrollGroup $group, PayrollPeriod $period): void
    {
        abort_unless($group->company_id === Company::current()->id && $period->payroll_group_id === $group->id, 404);
    }

    /** @param callable(PayrollGroup, PayrollPeriod, iterable<Employee>): void $action */
    private function withinPeriod(PayrollGroup $group, PayrollPeriod $period, callable $action): void
    {
        $this->ensurePeriod($group, $period);
        $company = Company::current();
        DB::transaction(function () use ($company, $group, $period, $action): void {
            Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();
            $employees = $this->employees($group, $company)->lockForUpdate()->get();
            $locked = PayrollGroup::query()->where('company_id', $company->id)->lockForUpdate()->findOrFail($group->id);
            $action($locked, $locked->periods()->lockForUpdate()->findOrFail($period->id), $employees);
        }, attempts: 3);
    }

    private function requireUnlocked(PayrollPeriod $period): void
    {
        if ($period->locked_at !== null) {
            throw ValidationException::withMessages(['revision' => 'This cutoff is locked. Record a supplemental adjustment instead.']);
        }
    }

    private function digest(mixed $value): string
    {
        return hash('sha256', $this->json($value));
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }
}
