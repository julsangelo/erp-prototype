<?php

namespace Database\Factories;

use App\Models\Employee;
use App\Models\EmployeeCompensation;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmployeeCompensation> */
class EmployeeCompensationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'employee_id' => Employee::factory(),
            'effective_from' => '2027-01-01',
            'pay_basis' => 'monthly',
            'basic_rate_units' => 320000000,
            'change_reason' => 'Initial basic rate',
        ];
    }
}
