<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\EmploymentClassification;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<EmploymentClassification> */
class EmploymentClassificationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('CLASS-??##')),
            'name' => fake()->unique()->word(),
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
