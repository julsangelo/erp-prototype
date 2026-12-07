<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\UomCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UomCategory>
 */
class UomCategoryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'name' => fake()->unique()->word().' units',
        ];
    }
}
