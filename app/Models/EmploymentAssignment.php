<?php

namespace App\Models;

use Database\Factories\EmploymentAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $employee_id
 * @property int|null $worksite_id
 * @property int|null $department_id
 * @property int|null $job_position_id
 * @property int|null $employment_classification_id
 * @property int|null $payroll_group_id
 * @property int|null $manager_id
 * @property int|null $created_by
 * @property string $effective_from
 */
#[Fillable([
    'effective_from', 'worksite_id', 'department_id', 'job_position_id',
    'employment_classification_id', 'payroll_group_id', 'manager_id',
])]
class EmploymentAssignment extends Model
{
    /** @use HasFactory<EmploymentAssignmentFactory> */
    use HasFactory;

    public const array ORGANIZATION_FIELDS = [
        'worksite_id', 'department_id', 'job_position_id', 'employment_classification_id', 'payroll_group_id',
    ];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    protected function casts(): array
    {
        return [
            'worksite_id' => 'integer',
            'department_id' => 'integer',
            'job_position_id' => 'integer',
            'employment_classification_id' => 'integer',
            'payroll_group_id' => 'integer',
            'manager_id' => 'integer',
        ];
    }
}
