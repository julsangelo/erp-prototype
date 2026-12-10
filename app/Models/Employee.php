<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\EmployeeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * @property int $id
 * @property int $company_id
 * @property string $employee_number
 * @property string $legal_name
 * @property string|null $display_name
 * @property string|null $work_email
 * @property string|null $work_phone
 * @property string $status
 * @property CarbonInterface|null $hire_date
 * @property int|null $user_id
 * @property int|null $worksite_id
 * @property int|null $department_id
 * @property int|null $job_position_id
 * @property int|null $employment_classification_id
 * @property int|null $payroll_group_id
 * @property string|null $pay_basis
 * @property-read Department|null $department
 * @property-read Worksite|null $worksite
 * @property-read JobPosition|null $jobPosition
 * @property-read EmploymentClassification|null $employmentClassification
 */
#[Fillable([
    'legal_name', 'display_name', 'work_email', 'work_phone', 'hire_date', 'user_id',
    'worksite_id', 'department_id', 'job_position_id', 'employment_classification_id', 'payroll_group_id', 'pay_basis',
])]
class Employee extends Model
{
    /** @use HasFactory<EmployeeFactory> */
    use HasFactory;

    public const string DRAFT = 'draft';

    /** Payroll eligibility additionally requires compensation and government setup. */
    public const string ACTIVE = 'active';

    public const string INACTIVE = 'inactive';

    protected $attributes = ['status' => self::DRAFT];

    protected static function booted(): void
    {
        static::updating(function (Employee $employee): void {
            if ($employee->isDirty('employee_number')) {
                throw new LogicException('Employee numbers cannot be changed.');
            }
        });
    }

    /** @param Builder<Employee> $query */
    #[Scope]
    protected function forCompany(Builder $query, Company $company): void
    {
        $query->where('company_id', $company->id);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Worksite, $this> */
    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class);
    }

    /** @return BelongsTo<JobPosition, $this> */
    public function jobPosition(): BelongsTo
    {
        return $this->belongsTo(JobPosition::class);
    }

    /** @return BelongsTo<EmploymentClassification, $this> */
    public function employmentClassification(): BelongsTo
    {
        return $this->belongsTo(EmploymentClassification::class);
    }

    /** @return HasMany<EmploymentAssignment, $this> */
    public function employmentAssignments(): HasMany
    {
        return $this->hasMany(EmploymentAssignment::class);
    }

    /** @return HasMany<EmployeeCompensation, $this> */
    public function compensations(): HasMany
    {
        return $this->hasMany(EmployeeCompensation::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'hire_date' => 'date',
            'user_id' => 'integer',
            'worksite_id' => 'integer',
            'department_id' => 'integer',
            'job_position_id' => 'integer',
            'employment_classification_id' => 'integer',
            'payroll_group_id' => 'integer',
        ];
    }
}
