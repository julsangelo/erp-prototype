<?php

namespace Database\Factories;

use App\Models\PayrollGroup;
use App\Models\PayrollPeriod;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<PayrollPeriod> */
class PayrollPeriodFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'payroll_group_id' => PayrollGroup::factory(),
            'cutoff_start' => '2027-01-01',
            'cutoff_end' => '2027-01-15',
            'pay_date' => '2027-01-20',
        ];
    }
}
