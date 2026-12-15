<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PayrollRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $payroll_group_id
 * @property int $payroll_period_id
 * @property int|null $original_run_id
 * @property CarbonImmutable $pay_date
 * @property string $run_type
 * @property string $state
 * @property int $revision
 * @property string|null $reason
 * @property string|null $source_cutoff_revision
 * @property array<string, mixed>|null $frozen_summary
 * @property-read PayrollGroup $group
 * @property-read PayrollPeriod $period
 */
class PayrollRun extends Model
{
    /** @use HasFactory<PayrollRunFactory> */
    use HasFactory;

    public const string Draft = 'draft';

    public const string Calculated = 'calculated';

    public const string Regular = 'regular';

    public const string Supplemental = 'supplemental';

    public const string Adjustment = 'adjustment';

    public const array TYPES = [self::Regular => 'Regular', self::Supplemental => 'Supplemental', self::Adjustment => 'Adjustment'];

    protected $attributes = ['state' => self::Draft, 'revision' => 1];

    protected $hidden = ['reason', 'frozen_summary', 'regular_slot'];

    /** @return BelongsTo<PayrollGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(PayrollGroup::class, 'payroll_group_id');
    }

    /** @return BelongsTo<PayrollPeriod, $this> */
    public function period(): BelongsTo
    {
        return $this->belongsTo(PayrollPeriod::class, 'payroll_period_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer', 'payroll_group_id' => 'integer', 'payroll_period_id' => 'integer',
            'original_run_id' => 'integer', 'revision' => 'integer', 'pay_date' => 'immutable_date:Y-m-d',
            'frozen_summary' => 'array',
        ];
    }
}
