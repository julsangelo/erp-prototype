<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\PayrollComponentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $label
 * @property string $category
 * @property string $classification
 * @property string $calculation_mode
 * @property string|null $value_units
 * @property string $tax_treatment
 * @property string $contribution_treatment
 * @property string|null $contribution_scheme
 * @property CarbonImmutable $effective_from
 * @property CarbonImmutable|null $effective_until
 * @property bool $is_active
 */
#[Fillable([
    'label', 'category', 'calculation_mode', 'tax_treatment', 'contribution_treatment',
    'contribution_scheme', 'effective_from', 'effective_until', 'is_active',
])]
class PayrollComponent extends Model
{
    /** @use HasFactory<PayrollComponentFactory> */
    use HasFactory;

    public const int VALUE_SCALE = 4;

    public const array CATEGORIES = [
        'basic_pay' => 'Basic pay',
        'allowance' => 'Allowance',
        'overtime' => 'Overtime',
        'premium' => 'Premium',
        'absence' => 'Absence',
        'undertime' => 'Undertime',
        'loan' => 'Loan',
        'earning_adjustment' => 'Earning adjustment',
        'deduction_adjustment' => 'Deduction adjustment',
        'employee_contribution' => 'Employee contribution',
        'employer_contribution' => 'Employer contribution',
    ];

    public const array CLASSIFICATIONS = [
        'earning' => 'Earning',
        'deduction' => 'Employee deduction',
        'employer_liability' => 'Employer liability',
    ];

    public const array MODES = ['amount' => 'Amount', 'rate' => 'Rate (decimal multiplier)'];

    public const array TAX = ['unknown' => 'Unknown', 'taxable' => 'Taxable', 'non_taxable' => 'Non-taxable', 'not_applicable' => 'Not applicable'];

    public const array BASIS = ['unknown' => 'Unknown', 'included' => 'Included', 'excluded' => 'Excluded', 'not_applicable' => 'Not applicable'];

    public const array CONTRIBUTION_SCHEMES = ['sss' => 'SSS', 'philhealth' => 'PhilHealth', 'pag_ibig' => 'Pag-IBIG'];

    public const array CONTRIBUTION_CATEGORIES = ['employee_contribution', 'employer_contribution'];

    public static function classificationFor(string $category): string
    {
        return match ($category) {
            'basic_pay', 'allowance', 'overtime', 'premium', 'earning_adjustment' => 'earning',
            'absence', 'undertime', 'loan', 'deduction_adjustment', 'employee_contribution' => 'deduction',
            'employer_contribution' => 'employer_liability',
            default => throw new \InvalidArgumentException('Unsupported payroll component category.'),
        };
    }

    public function value(): ?string
    {
        return $this->value_units === null ? null : (string) BigDecimal::ofUnscaledValue($this->value_units, self::VALUE_SCALE);
    }

    public function appliesOn(string $date): bool
    {
        return $this->is_active && $this->effective_from->toDateString() <= $date
            && ($this->effective_until === null || $this->effective_until->toDateString() >= $date);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer', 'value_units' => 'string',
            'effective_from' => 'immutable_date:Y-m-d', 'effective_until' => 'immutable_date:Y-m-d', 'is_active' => 'boolean',
        ];
    }
}
