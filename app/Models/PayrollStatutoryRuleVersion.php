<?php

namespace App\Models;

use App\Support\StatutoryRuleTable;
use Carbon\CarbonImmutable;
use Database\Factories\PayrollStatutoryRuleVersionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * @phpstan-import-type Bracket from StatutoryRuleTable
 *
 * @property int $id
 * @property int $company_id
 * @property string $agency
 * @property string $rule_type
 * @property string $table_frequency
 * @property string $effective_from
 * @property string $effective_until
 * @property string $status
 * @property int $revision
 * @property string|null $source_url
 * @property string|null $source_reference
 * @property string|null $source_published_on
 * @property string|null $source_effective_on
 * @property string|null $source_coverage_until
 * @property list<Bracket> $brackets
 * @property list<array{component_id: int, treatment: string, exemption_group?: string, annual_cap?: string}> $earning_treatments
 * @property int|null $verified_by
 * @property CarbonImmutable|null $verified_at
 * @property string|null $verification_notes
 * @property int|null $replaces_version_id
 * @property int|null $retired_by
 * @property CarbonImmutable|null $retired_at
 */
#[Fillable([
    'agency', 'table_frequency', 'effective_from', 'effective_until', 'distribution',
    'rounding_mode', 'rounding_scale', 'brackets', 'earning_treatments', 'source_url',
    'source_reference', 'source_published_on', 'source_effective_on', 'source_coverage_until',
])]
class PayrollStatutoryRuleVersion extends Model
{
    /** @use HasFactory<PayrollStatutoryRuleVersionFactory> */
    use HasFactory;

    public const string Draft = 'draft';

    public const string Verified = 'verified';

    public const string Retired = 'retired';

    public const array AGENCIES = ['sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pag_ibig' => 'Pag-IBIG', 'bir' => 'BIR'];

    public const array BASIS = [
        'sss' => 'Monthly gross compensation',
        'philhealth' => 'Monthly basic salary',
        'pag_ibig' => 'Monthly fund salary',
        'bir' => 'Taxable compensation for the pay period',
    ];

    public const array DISTRIBUTIONS = [
        'month_end' => 'Collect the monthly amount in the final payroll of the month',
        'month_to_date' => 'Reconcile month-to-date liability against prior deductions',
        'per_period' => 'Apply the matching pay-period table',
    ];

    public const array ROUNDING = ['half_up' => 'Round half up', 'half_even' => 'Round half to even', 'down' => 'Round down'];

    protected $attributes = ['status' => self::Draft, 'revision' => 1, 'brackets' => '[]', 'earning_treatments' => '[]'];

    protected static function booted(): void
    {
        static::updating(function (self $version): void {
            $originalStatus = $version->getOriginal('status');
            if ($originalStatus === self::Draft) {
                return;
            }

            $retiring = $originalStatus === self::Verified && $version->status === self::Retired;
            if (! $retiring || array_diff(array_keys($version->getDirty()), ['status', 'retired_at', 'retired_by', 'updated_at']) !== []) {
                throw new LogicException('Published statutory rule content is immutable.');
            }
        });

        static::deleting(function (self $version): void {
            if ($version->getOriginal('status') !== self::Draft) {
                throw new LogicException('Published statutory rules must be retained.');
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'rounding_scale' => 'integer',
            'revision' => 'integer',
            'brackets' => 'array',
            'earning_treatments' => 'array',
            'verified_at' => 'immutable_datetime',
            'retired_at' => 'immutable_datetime',
        ];
    }
}
