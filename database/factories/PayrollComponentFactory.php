<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PayrollComponent;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollComponent> */
class PayrollComponentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('COMP-??##')),
            'label' => 'Basic pay',
            'category' => 'basic_pay',
            'classification' => 'earning',
            'calculation_mode' => 'amount',
            'tax_treatment' => 'taxable',
            'contribution_treatment' => 'included',
            'effective_from' => '2027-01-01',
            'is_active' => true,
        ];
    }
}
