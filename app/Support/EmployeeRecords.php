<?php

namespace App\Support;

use App\Models\Company;
use App\Models\Department;
use App\Models\Employee;
use App\Models\EmploymentAssignment;
use App\Models\EmploymentClassification;
use App\Models\JobPosition;
use App\Models\PayrollGroup;
use App\Models\User;
use App\Models\Worksite;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmployeeRecords
{
    public function __construct(private EmploymentHistory $history) {}

    /** @var array<string, class-string<Department|EmploymentClassification|JobPosition|PayrollGroup|Worksite>> */
    private const array REFERENCES = [
        'worksite_id' => Worksite::class,
        'department_id' => Department::class,
        'job_position_id' => JobPosition::class,
        'employment_classification_id' => EmploymentClassification::class,
        'payroll_group_id' => PayrollGroup::class,
    ];

    /** @param array<string, mixed> $attributes */
    public function create(Company $company, array $attributes): Employee
    {
        for ($attempt = 1; ; $attempt++) {
            $number = 'EMP-'.strtoupper(Str::random(12));

            try {
                return DB::transaction(function () use ($company, $attributes, $number): Employee {
                    $employee = new Employee($attributes);
                    $employee->company_id = $company->id;
                    $employee->employee_number = $number;
                    $this->references($company, $employee);
                    $this->validateAccountLink($company, $employee);
                    $this->persist($employee, 'created');

                    return $employee;
                }, attempts: 3);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt >= 3 || ! Employee::query()->forCompany($company)->where('employee_number', $number)->exists()) {
                    throw $exception;
                }
            }
        }
    }

    /** @param array<string, mixed> $attributes */
    public function update(Company $company, Employee $employee, array $attributes): void
    {
        DB::transaction(function () use ($company, $employee, $attributes): void {
            $record = $this->lock($company, $employee);
            $record->fill($attributes);

            $changedAssignments = array_intersect(EmploymentAssignment::ORGANIZATION_FIELDS, array_keys($record->getDirty()));
            if ($changedAssignments !== [] && ($record->status !== Employee::DRAFT || $record->employmentAssignments()->exists())) {
                $this->references($company, $record);
                throw ValidationException::withMessages(array_fill_keys($changedAssignments, 'Record this change with an effective date.'));
            }

            if ($record->isDirty([...array_keys(self::REFERENCES), 'hire_date', 'pay_basis'])) {
                if ($record->status === Employee::ACTIVE) {
                    $this->validateCurrentEmployment($company, $record);
                } else {
                    $this->references($company, $record);
                }
            }

            if ($record->isDirty('user_id')) {
                $this->validateAccountLink($company, $record);
            }

            $this->persist($record, 'updated');
        }, attempts: 3);
    }

    public function activate(Company $company, Employee $employee): void
    {
        DB::transaction(function () use ($company, $employee): void {
            $record = $this->lock($company, $employee);
            $this->validateCurrentEmployment($company, $record);
            $record->status = Employee::ACTIVE;
            $this->persist($record, 'activated');
        }, attempts: 3);
    }

    public function deactivate(Company $company, Employee $employee): void
    {
        DB::transaction(function () use ($company, $employee): void {
            $record = $this->lock($company, $employee);

            $record->status = Employee::INACTIVE;
            $this->persist($record, 'inactivated');
        }, attempts: 3);
    }

    private function lock(Company $company, Employee $employee): Employee
    {
        return Employee::query()->forCompany($company)->whereKey($employee->id)->lockForUpdate()->firstOrFail();
    }

    private function validateCurrentEmployment(Company $company, Employee $employee): void
    {
        $current = clone $employee;
        $today = today()->toDateString();
        $assignment = $this->history->assignmentAt($employee, $today);
        if ($assignment !== null) {
            $current->fill($assignment->only(EmploymentAssignment::ORGANIZATION_FIELDS));
        }
        $this->validateActivation($current, $this->references($company, $current));
    }

    /** @return array<string, Model> */
    private function references(Company $company, Employee $employee): array
    {
        $references = [];

        foreach (self::REFERENCES as $field => $model) {
            $id = $employee->getAttribute($field);
            if ($id !== null) {
                $references[$field] = $model::query()->where('company_id', $company->id)
                    ->whereKey($id)->lockForUpdate()->firstOrFail();
            }
        }

        return $references;
    }

    private function validateAccountLink(Company $company, Employee $employee): void
    {
        if ($employee->user_id === null) {
            return;
        }

        // Lock the account so competing employee writes cannot both claim the link.
        User::query()->whereKey($employee->user_id)->lockForUpdate()->firstOrFail();
        $existing = Employee::query()->forCompany($company)->where('user_id', $employee->user_id)
            ->when($employee->exists, fn ($query) => $query->whereKeyNot($employee->id))
            ->lockForUpdate()->first(['id']);

        if ($existing !== null) {
            throw ValidationException::withMessages(['user_id' => 'This workspace account is already linked to an employee.']);
        }
    }

    /** @param array<string, Model> $references */
    private function validateActivation(Employee $employee, array $references): void
    {
        $worksite = $references['worksite_id'] ?? null;
        $department = $references['department_id'] ?? null;
        $position = $references['job_position_id'] ?? null;
        $classification = $references['employment_classification_id'] ?? null;

        $errors = array_filter([
            'worksite_id' => $worksite instanceof Worksite && $worksite->is_active ? null : 'Select an active worksite.',
            'department_id' => $department instanceof Department && $department->status === RecordStatus::Active ? null : 'Select an active department.',
            'job_position_id' => $position instanceof JobPosition && $position->is_active && $position->department_id === $employee->department_id
                ? null : 'Select an active position in the employee’s department.',
            'employment_classification_id' => $classification instanceof EmploymentClassification && $classification->is_active
                ? null : 'Select an active employment classification.',
            'hire_date' => $employee->hire_date === null ? 'Enter the hire date.' : null,
            'pay_basis' => isset(PayrollPolicy::PAY_BASES[$employee->pay_basis]) ? null : 'Select a pay basis.',
            'payroll_group_id' => isset($references['payroll_group_id']) ? null : 'Select a payroll group.',
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function persist(Employee $employee, string $event): void
    {
        if ($employee->isDirty()) {
            $employee->save();
            ActivityLogger::record("hr.employee.{$event}", $employee, 'Employee record '.$event.'.');
        }
    }
}
