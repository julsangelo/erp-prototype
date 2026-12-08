<?php

namespace Database\Factories;

use App\Models\Company;
use App\Models\Supplier;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\RecordStatus;
use App\Purchasing\Enums\VatStatus;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Supplier>
 */
class SupplierFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'code' => strtoupper(fake()->unique()->bothify('SUP-####')),
            'name' => fake()->unique()->company(),
            'tin' => fake()->numerify('###-###-###-00000'),
            'vat_status' => VatStatus::Vat,
            'city' => fake()->city(),
            'contact_person' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'default_ewt_atc' => 'WC158',
            'default_ewt_rate' => '1.0000',
            'service_ewt_atc' => 'WC160',
            'service_ewt_rate' => '2.0000',
            'payment_terms_days' => 30,
            'currency' => 'PHP',
            'match_mode' => MatchMode::ThreeWay,
            'default_line_type' => LineType::Stock,
            'is_preferred' => false,
            'status' => RecordStatus::Active,
        ];
    }

    public function archived(): static
    {
        return $this->state(fn (array $attributes) => ['status' => RecordStatus::Archived]);
    }
}
