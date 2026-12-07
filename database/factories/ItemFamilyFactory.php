<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\ItemFamily;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ItemFamily>
 */
class ItemFamilyFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => fake()->unique()->bothify('FAM-###'),
            'name' => ucfirst(fake()->unique()->word()).' family',
            'base_uom_id' => fn (): int => ItemFactory::unitId('pcs'),
        ];
    }
}
