<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Worksite;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Worksite> */
class WorksiteFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('WS-??###')),
            'name' => fake()->company().' Office',
            'address' => fake()->streetAddress(),
            'timezone' => 'Asia/Manila',
            'is_active' => true,
        ];
    }

    public function inactive(): static
    {
        return $this->state(['is_active' => false]);
    }
}
