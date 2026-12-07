<?php

namespace Database\Factories;

use App\Inventory\Enums\LocationType;
use App\Models\Company;
use App\Models\Location;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Location>
 */
class LocationFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'warehouse_id' => Warehouse::factory(),
            'code' => fake()->unique()->bothify('LOC/??-##'),
            'name' => ucfirst(fake()->word()),
            'type' => LocationType::Internal,
        ];
    }

    public function quarantine(): static
    {
        return $this->state(fn (array $attributes) => ['is_quarantine' => true]);
    }
}
