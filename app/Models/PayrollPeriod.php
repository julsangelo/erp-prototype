<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\PayrollPeriodFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $payroll_group_id
 * @property CarbonImmutable $cutoff_start
 * @property CarbonImmutable $cutoff_end
 * @property CarbonImmutable $pay_date
 * @property CarbonImmutable|null $locked_at
 */
#[Fillable(['cutoff_start', 'cutoff_end', 'pay_date'])]
class PayrollPeriod extends Model
{
    /** @use HasFactory<PayrollPeriodFactory> */
    use HasFactory;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'payroll_group_id' => 'integer',
            'cutoff_start' => 'immutable_date:Y-m-d',
            'cutoff_end' => 'immutable_date:Y-m-d',
            'pay_date' => 'immutable_date:Y-m-d',
            'locked_at' => 'immutable_datetime',
        ];
    }
}
