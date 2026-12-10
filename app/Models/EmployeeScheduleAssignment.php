<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\EmployeeScheduleAssignmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $employee_id
 * @property int $work_shift_id
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_until
 * @property-read WorkShift $workShift
 */
#[Fillable(['effective_from', 'effective_until'])]
class EmployeeScheduleAssignment extends Model
{
    /** @use HasFactory<EmployeeScheduleAssignmentFactory> */
    use HasFactory;

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<WorkShift, $this> */
    public function workShift(): BelongsTo
    {
        return $this->belongsTo(WorkShift::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['effective_from' => 'immutable_date:Y-m-d', 'effective_until' => 'immutable_date:Y-m-d'];
    }
}
