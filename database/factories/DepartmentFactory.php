<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Department;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Department>
 */
class DepartmentFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('D??##')),
            'name' => ucfirst(fake()->unique()->word()).' department',
            'status' => RecordStatus::Active,
        ];
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => ['status' => RecordStatus::Archived]);
    }
}
