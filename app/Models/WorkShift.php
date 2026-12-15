<?php

namespace App\Models;

use App\Support\ShiftPattern;
use Database\Factories\WorkShiftFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property string $code
 * @property string $timezone
 * @property string $starts_at
 * @property string $ends_at
 * @property bool $ends_next_day
 * @property string $work_date_attribution
 * @property string $holiday_rest_day
 * @property list<int> $working_days
 * @property list<array{offset: int, minutes: int, paid: bool}> $breaks
 * @property bool $is_active
 */
#[Fillable(['name', 'code', 'timezone', 'starts_at', 'ends_at', 'ends_next_day', 'work_date_attribution', 'holiday_rest_day', 'working_days', 'breaks'])]
class WorkShift extends Model
{
    /** @use HasFactory<WorkShiftFactory> */
    use HasFactory;

    protected $attributes = ['is_active' => true, 'timezone' => 'Asia/Manila'];

    /** @return HasMany<EmployeeScheduleAssignment, $this> */
    public function scheduleAssignments(): HasMany
    {
        return $this->hasMany(EmployeeScheduleAssignment::class);
    }

    public function pattern(): ShiftPattern
    {
        return new ShiftPattern(
            $this->timezone, $this->starts_at, $this->ends_at, $this->ends_next_day,
            $this->work_date_attribution, $this->working_days, $this->breaks,
        );
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer', 'ends_next_day' => 'boolean', 'is_active' => 'boolean',
            'working_days' => 'array', 'breaks' => 'array',
        ];
    }
}
