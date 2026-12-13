<?php

namespace App\Models;

use Database\Factories\PayrollGroupFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string $currency
 * @property string $timezone
 * @property string $pay_basis
 * @property string $frequency
 * @property string|null $proration_method
 * @property string|null $scheduled_days
 * @property string|null $scheduled_hours
 * @property string|null $holiday_treatment
 * @property string|null $rounding_mode
 * @property string|null $overtime_policy
 * @property string|null $lateness_policy
 * @property string|null $holiday_rest_day_policy
 * @property string|null $negative_net_policy
 * @property int|null $rounding_scale
 */
#[Fillable([
    'code', 'name', 'currency', 'timezone', 'pay_basis', 'frequency',
    'proration_method', 'scheduled_days', 'scheduled_hours', 'holiday_treatment', 'rounding_mode', 'rounding_scale',
    'overtime_policy', 'lateness_policy', 'holiday_rest_day_policy', 'negative_net_policy',
])]
class PayrollGroup extends Model
{
    /** @use HasFactory<PayrollGroupFactory> */
    use HasFactory;

    /** @return HasMany<PayrollPeriod, $this> */
    public function periods(): HasMany
    {
        return $this->hasMany(PayrollPeriod::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'scheduled_days' => 'decimal:4',
            'scheduled_hours' => 'decimal:4',
            'rounding_scale' => 'integer',
        ];
    }
}
