<?php

namespace Database\Factories;

use App\Inventory\Enums\ReasonAffects;
use App\Models\Company;
use App\Models\ReasonCode;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<ReasonCode>
 */
class ReasonCodeFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => fake()->unique()->lexify('R??'),
            'name' => ucfirst(fake()->word()).' '.fake()->word(),
            'affects' => ReasonAffects::Adjustment,
        ];
    }
}
