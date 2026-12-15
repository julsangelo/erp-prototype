<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\PayrollGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollGroup> */
class PayrollGroupFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('PAY-??##')),
            'name' => fake()->unique()->word(),
            'currency' => 'PHP',
            'timezone' => 'Asia/Manila',
            'pay_basis' => 'monthly',
            'frequency' => 'semi_monthly',
        ];
    }

    public function withPolicy(): static
    {
        return $this->state([
            'proration_method' => 'scheduled_hours',
            'scheduled_days' => '10.1250',
            'scheduled_hours' => '81.1250',
            'holiday_treatment' => 'exclude_scheduled',
            'rounding_mode' => 'half_even',
            'rounding_scale' => 2,
        ]);
    }
}
