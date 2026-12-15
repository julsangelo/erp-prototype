<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PayrollStatutoryRuleVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollStatutoryRuleVersion> */
class PayrollStatutoryRuleVersionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'agency' => 'sss',
            'rule_type' => 'contribution',
            'table_frequency' => 'monthly',
            'effective_from' => '2027-01-01',
            'effective_until' => '2027-01-31',
            'distribution' => 'month_to_date',
            'rounding_mode' => 'half_up',
            'rounding_scale' => 2,
        ];
    }

    public function verified(): static
    {
        return $this->state([
            'status' => PayrollStatutoryRuleVersion::Verified,
            'verified_at' => '2026-12-01 00:00:00',
            'verification_notes' => 'Synthetic test version. No statutory rates.',
        ]);
    }
}
