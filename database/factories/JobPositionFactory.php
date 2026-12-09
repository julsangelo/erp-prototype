<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Department;
use App\Models\JobPosition;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<JobPosition> */
class JobPositionFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'department_id' => fn (array $attributes) => Department::factory()->state(['company_id' => $attributes['company_id']]),
            'code' => strtoupper(fake()->unique()->bothify('POS-??##')),
            'title' => fake()->jobTitle(),
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
