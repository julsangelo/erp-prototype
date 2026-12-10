<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\LeaveType;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<LeaveType> */
class LeaveTypeFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('LEAVE-????####')),
            'name' => fake()->words(2, true),
            'treatment' => 'paid',
            'unit' => 'working_days',
            'accrual_frequency' => 'none',
            'is_active' => true,
        ];
    }

    public function unpaid(): static
    {
        return $this->state(['treatment' => 'unpaid']);
    }
}
