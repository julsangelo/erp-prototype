<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmployeeCompensation;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentClassification;
use App\Models\JobPosition;
use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use App\Models\Worksite;
use App\Purchasing\Enums\RecordStatus;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class EmploymentHistory
{
    private const array REFERENCES = [
        'worksite_id' => Worksite::class,
        'department_id' => Department::class,
        'job_position_id' => JobPosition::class,
        'employment_classification_id' => EmploymentClassification::class,
        'payroll_group_id' => PayrollGroup::class,
        'manager_id' => Employee::class,
    ];

    /** Dates are inclusive at the start and exclusive at the next revision's start. */
    public function assignmentAt(Employee $employee, string $date): ?EmploymentAssignment
    {
        return $employee->employmentAssignments()->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->first();
    }

    public function compensationAt(Employee $employee, string $date): ?EmployeeCompensation
    {
        return $employee->compensations()->where('effective_from', '<=', $date)
            ->orderByDesc('effective_from')->first();
    }

    /**
     * Resolve the portions of the inclusive cutoff during which the employee belongs to the period's group.
     *
     * @return list<array{start: string, end: string, assignment_id: ?int, assignment: array<string, ?int>, compensation: ?EmployeeCompensation}>
     */
    public function forPayrollPeriod(Employee $employee, PayrollPeriod $period): array
    {
        $company = Company::current();
        abort_if($employee->company_id !== $company->id, 404);
        PayrollGroup::query()->where('company_id', $company->id)->findOrFail($period->payroll_group_id);
        $start = $period->cutoff_start->toDateString();
        $end = $period->cutoff_end->toDateString();

        $assignment = $this->assignmentAt($employee, $start);
        $compensation = $this->compensationAt($employee, $start);
        $assignments = $employee->employmentAssignments()->where('effective_from', '>', $start)
            ->where('effective_from', '<=', $end)->get()->keyBy('effective_from');
        $compensations = $employee->compensations()->where('effective_from', '>', $start)
            ->where('effective_from', '<=', $end)->get()->keyBy('effective_from');
        $dates = $assignments->keys()->merge($compensations->keys())->unique()->sort()
            ->map(fn (int|string $date): string => (string) $date);
        $boundaries = [...$dates->all(), null];
        $segments = [];

        foreach ($boundaries as $boundary) {
            $values = $this->assignmentValues($employee, $assignment);
            if ($values['payroll_group_id'] === $period->payroll_group_id) {
                $segments[] = [
                    'start' => $start,
                    'end' => $boundary === null ? $end : CarbonImmutable::parse($boundary)->subDay()->toDateString(),
                    'assignment_id' => $assignment?->id,
                    'assignment' => $values,
                    'compensation' => $compensation,
                ];
            }
            if ($boundary === null) {
                break;
            }
            $assignment = $assignments->get($boundary, $assignment);
            $compensation = $compensations->get($boundary, $compensation);
            $start = $boundary;
        }

        return $segments;
    }

    /** @return array<string, ?int> */
    public function assignmentValues(Employee $employee, ?EmploymentAssignment $assignment): array
    {
        return [
            ...($assignment ?? $employee)->only(EmploymentAssignment::ORGANIZATION_FIELDS),
            'manager_id' => $assignment?->manager_id,
        ];
    }

    public function assignmentVersion(Employee $employee, ?EmploymentAssignment $assignment, string $date): string
    {
        return hash('sha256', json_encode([
            $employee->id, $date, $assignment?->id, $this->assignmentValues($employee, $assignment),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param  Collection<int, EmploymentAssignment>|null  $history
     * @return array<string, array<int, string>>
     */
    public function assignmentLabels(Company $company, ?Collection $history = null): array
    {
        $options = [];
        foreach (self::REFERENCES as $field => $model) {
            $ids = $history?->pluck($field)->filter()->unique()->values()->all();
            if ($model === Employee::class) {
                $options[$field] = Employee::query()->forCompany($company)
                    ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
                    ->orderBy('legal_name')->get(['id', 'legal_name', 'display_name'])
                    ->mapWithKeys(fn (Employee $employee): array => [$employee->id => $employee->display_name ?? $employee->legal_name])->all();
            } else {
                $label = $model === JobPosition::class ? 'title' : 'name';
                $options[$field] = $model::query()->where('company_id', $company->id)
                    ->when($ids !== null, fn (Builder $query) => $query->whereKey($ids))
                    ->orderBy($label)->pluck($label, 'id')->all();
            }
        }

        return $options;
    }

    /** @return Builder<Employee> */
    public function teamRosterAt(Company $company, string $date, int $userId): Builder
    {
        return $this->rosterAt($company, $date)
            ->join('employees as team_manager', function (JoinClause $join): void {
                $join->on('team_manager.company_id', '=', 'employees.company_id')
                    ->on(fn (JoinClause $match) => $match->on('team_manager.id', '=', 'employees.id')
                        ->orOn('team_manager.id', '=', 'assignment.manager_id'));
            })
            ->where('team_manager.user_id', $userId)
            ->where('team_manager.status', Employee::ACTIVE);
    }

    /** @return Builder<Employee> */
    public function rosterAt(Company $company, string $date): Builder
    {
        $starts = EmploymentAssignment::query()
            ->whereIn('employee_id', Employee::query()->forCompany($company)->select('id'))
            ->where('effective_from', '<=', $date)
            ->selectRaw('employee_id, MAX(effective_from) AS effective_from')
            ->groupBy('employee_id');

        return Employee::query()->where('employees.company_id', $company->id)
            ->leftJoinSub($starts, 'current_start', 'current_start.employee_id', '=', 'employees.id')
            ->leftJoin('employment_assignments as assignment', function (JoinClause $join): void {
                $join->on('assignment.employee_id', '=', 'current_start.employee_id')
                    ->on('assignment.effective_from', '=', 'current_start.effective_from');
            });
    }

    /**
     * @param  value-of<EmploymentAssignment::ORGANIZATION_FIELDS>  $field
     * @return literal-string
     */
    public function rosterField(string $field): string
    {
        return match ($field) {
            'worksite_id' => 'CASE WHEN assignment.id IS NULL THEN employees.worksite_id ELSE assignment.worksite_id END',
            'department_id' => 'CASE WHEN assignment.id IS NULL THEN employees.department_id ELSE assignment.department_id END',
            'job_position_id' => 'CASE WHEN assignment.id IS NULL THEN employees.job_position_id ELSE assignment.job_position_id END',
            'employment_classification_id' => 'CASE WHEN assignment.id IS NULL THEN employees.employment_classification_id ELSE assignment.employment_classification_id END',
            'payroll_group_id' => 'CASE WHEN assignment.id IS NULL THEN employees.payroll_group_id ELSE assignment.payroll_group_id END',
        };
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<array{id: int, group: string, start: string, end: string}>
     */
    public function recordAssignment(Company $company, Employee $employee, int $actorId, array $attributes): array
    {
        return DB::transaction(function () use ($company, $employee, $actorId, $attributes): array {
            $employee = $this->lockEmployee($company, $employee);
            $date = $attributes['effective_from'];
            $history = $employee->employmentAssignments()->orderBy('effective_from')->get();
            $next = $this->nextStart($history, $date);
            $previous = $history->last(fn (EmploymentAssignment $row): bool => $row->effective_from < $date);
            if (isset($attributes['assignment_version']) && $attributes['assignment_version'] !== $this->assignmentVersion($employee, $previous, $date)) {
                throw ValidationException::withMessages(['effective_from' => 'The assignment for this date has changed. Reload the date before saving.']);
            }
            $previousFields = $this->assignmentValues($employee, $previous);
            $this->validateReferences($company, $employee, $attributes, $previousFields);
            $managerId = isset($attributes['manager_id']) ? (int) $attributes['manager_id'] : null;
            $this->ensureReportingLineIsAcyclic($company, $employee, $managerId, $date, $next);

            $assignment = new EmploymentAssignment($attributes);
            $assignment->created_by = $actorId;
            $employee->employmentAssignments()->save($assignment);
            ActivityLogger::record('hr.employee.assignment.recorded', $employee, 'Employment assignment recorded.');

            return $this->affectedPeriods($company, [
                [$previousFields['payroll_group_id'], $date, $next],
                [$assignment->payroll_group_id, $date, $next],
            ]);
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return list<array{id: int, group: string, start: string, end: string}>
     */
    public function recordCompensation(Company $company, Employee $employee, int $actorId, array $attributes): array
    {
        return DB::transaction(function () use ($company, $employee, $actorId, $attributes): array {
            $employee = $this->lockEmployee($company, $employee);
            $date = $attributes['effective_from'];
            $next = $this->nextStart($employee->compensations()->orderBy('effective_from')->get(), $date);

            $record = new EmployeeCompensation([
                'effective_from' => $date,
                'pay_basis' => $attributes['pay_basis'],
                'basic_rate_units' => (string) BigDecimal::of($attributes['basic_rate'])
                    ->toScale(EmployeeCompensation::RATE_SCALE)->getUnscaledValue(),
                'change_reason' => $attributes['change_reason'],
            ]);
            $record->created_by = $actorId;
            $employee->compensations()->save($record);
            ActivityLogger::record('hr.payroll.compensation.recorded', $employee, 'Compensation revision recorded.');

            return $this->affectedPeriods($company, $this->groupIntervals($employee, $date, $next));
        }, attempts: 3);
    }

    private function lockEmployee(Company $company, Employee $employee): Employee
    {
        // Serialize changes to both timelines so cycle validation and payroll impact use one consistent view.
        Company::query()->whereKey($company->id)->lockForUpdate()->firstOrFail();

        return Employee::query()->forCompany($company)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * @param  Collection<int, EmploymentAssignment>|Collection<int, EmployeeCompensation>  $history
     */
    private function nextStart(Collection $history, string $date): ?string
    {
        foreach ($history as $revision) {
            $start = $revision->effective_from;
            if ($start === $date) {
                throw ValidationException::withMessages(['effective_from' => 'A revision already starts on this date.']);
            }
            if ($start > $date) {
                return $start;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>  $previousFields
     */
    private function validateReferences(Company $company, Employee $employee, array $attributes, array $previousFields): void
    {
        $errors = [];
        foreach (self::REFERENCES as $field => $model) {
            if (! isset($attributes[$field])) {
                if ($employee->status === Employee::ACTIVE && $field !== 'manager_id') {
                    $errors[$field] = 'Select an assignment for this active employee.';
                }

                continue;
            }

            $record = $model::query()->where('company_id', $company->id)
                ->whereKey($attributes[$field])->lockForUpdate()->firstOrFail();
            $unchanged = (int) $attributes[$field] === $previousFields[$field];
            $active = match (true) {
                $record instanceof Department => $record->status === RecordStatus::Active,
                $record instanceof Employee => $record->status !== Employee::INACTIVE,
                $record instanceof EmploymentClassification, $record instanceof JobPosition, $record instanceof Worksite => $record->is_active,
                default => true,
            };

            if (! $active && ! $unchanged) {
                $errors[$field] = 'Select an active record.';
            }
            if ($record instanceof Employee && $record->id === $employee->id) {
                $errors[$field] = 'An employee cannot report to themselves.';
            }
            if ($record instanceof JobPosition && $record->department_id !== (int) ($attributes['department_id'] ?? 0)) {
                $errors[$field] = 'Select a position in the assigned department.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function ensureReportingLineIsAcyclic(Company $company, Employee $employee, ?int $manager, string $start, ?string $end): void
    {
        if ($manager === null) {
            return;
        }

        $managers = $this->rosterAt($company, $start)->pluck('assignment.manager_id', 'employees.id')->all();
        $this->ensureNoCycle($managers, $employee->id, $manager);

        $changesByDate = EmploymentAssignment::query()
            ->whereIn('employee_id', Employee::query()->forCompany($company)->select('id'))
            ->where('effective_from', '>', $start)
            ->when($end !== null, fn (Builder $query) => $query->where('effective_from', '<', $end))
            ->orderBy('effective_from')
            ->get(['employee_id', 'manager_id', 'effective_from'])
            ->groupBy('effective_from');

        foreach ($changesByDate as $changes) {
            foreach ($changes as $revision) {
                $managers[$revision->employee_id] = $revision->manager_id;
            }
            $this->ensureNoCycle($managers, $employee->id, $manager);
        }
    }

    /** @param array<int, int|null> $managers */
    private function ensureNoCycle(array $managers, int $employeeId, int $managerId): void
    {
        $seen = [$employeeId => true];
        for ($current = $managerId; $current !== null; $current = $managers[$current] ?? null) {
            if (isset($seen[$current])) {
                throw ValidationException::withMessages(['manager_id' => 'This reporting line would create a cycle.']);
            }
            $seen[$current] = true;
        }
    }

    /** @return list<array{int|null, string, string|null}> */
    private function groupIntervals(Employee $employee, string $start, ?string $end): array
    {
        $assignment = $this->assignmentAt($employee, $start);
        $group = $this->assignmentValues($employee, $assignment)['payroll_group_id'];
        $intervals = [];
        $changes = $employee->employmentAssignments()->where('effective_from', '>', $start)
            ->when($end !== null, fn (Builder $query) => $query->where('effective_from', '<', $end))
            ->orderBy('effective_from')->get();

        foreach ($changes as $change) {
            $boundary = $change->effective_from;
            $intervals[] = [$group, $start, $boundary];
            $start = $boundary;
            $group = $change->payroll_group_id;
        }

        $intervals[] = [$group, $start, $end];

        return $intervals;
    }

    /**
     * @param  list<array{int|null, string, string|null}>  $intervals
     * @return list<array{id: int, group: string, start: string, end: string}>
     */
    private function affectedPeriods(Company $company, array $intervals): array
    {
        $periods = [];
        foreach ($intervals as [$groupId, $start, $end]) {
            if ($groupId === null) {
                continue;
            }
            $group = PayrollGroup::query()->where('company_id', $company->id)->find($groupId);
            if ($group === null) {
                continue;
            }
            foreach ($group->periods()->where('cutoff_end', '>=', $start)
                ->when($end !== null, fn (Builder $query) => $query->where('cutoff_start', '<', $end))
                ->orderBy('cutoff_start')->get() as $period) {
                $periods[$period->id] = [
                    'id' => $period->id,
                    'group' => $group->name,
                    'start' => $period->cutoff_start->toDateString(),
                    'end' => $period->cutoff_end->toDateString(),
                ];
            }
        }

        return array_values($periods);
    }
}
