<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Uom;
use App\Models\UomCategory;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Uom>
 */
class UomFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'category_id' => UomCategory::factory(),
            'name' => fake()->unique()->word(),
            'symbol' => fake()->unique()->lexify('u????'),
            'ratio' => '1',
            'rounding_precision' => 4,
            'is_reference' => false,
        ];
    }

    /** A unit in the same category as $unit with the given ratio to the category reference. */
    public function sameCategoryAs(Uom $unit, string $ratio): static
    {
        return $this->state(fn (array $attributes) => ['category_id' => $unit->category_id, 'ratio' => $ratio]);
    }
}
