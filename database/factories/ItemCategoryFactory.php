<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ItemCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ItemCategory>
 */
class ItemCategoryFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'name' => ucfirst(fake()->unique()->word()),
            'code' => fake()->unique()->bothify('CAT-###??'),
        ];
    }
}
