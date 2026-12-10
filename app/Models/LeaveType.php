<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\LeaveTypeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $treatment
 * @property string $unit
 * @property int|null $employment_classification_id
 * @property int|null $minimum_service_days
 * @property string $accrual_frequency
 * @property int|null $accrual_units
 * @property int|null $carryover_month
 * @property int|null $carryover_limit_units
 * @property int|null $carryover_expiry_days
 * @property CarbonInterface|null $policy_starts_on
 * @property bool $is_active
 */
#[Fillable([
    'code', 'name', 'treatment', 'unit', 'employment_classification_id', 'minimum_service_days',
    'accrual_frequency', 'accrual_units', 'carryover_month', 'carryover_limit_units',
    'carryover_expiry_days', 'policy_starts_on', 'is_active',
])]
class LeaveType extends Model
{
    /** @use HasFactory<LeaveTypeFactory> */
    use HasFactory;

    protected $attributes = ['is_active' => true];

    public function isPaid(): bool
    {
        return $this->treatment === 'paid';
    }

    /** @return HasMany<LeaveBalanceEntry, $this> */
    public function balanceEntries(): HasMany
    {
        return $this->hasMany(LeaveBalanceEntry::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'employment_classification_id' => 'integer',
            'minimum_service_days' => 'integer',
            'accrual_units' => 'integer',
            'carryover_month' => 'integer',
            'carryover_limit_units' => 'integer',
            'carryover_expiry_days' => 'integer',
            'policy_starts_on' => 'date:Y-m-d',
            'is_active' => 'boolean',
        ];
    }
}
