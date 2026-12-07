<?php

namespace Database\Factories;

use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\Tracking;
use App\Inventory\InventoryBootstrapper;
use App\Models\Company;
use App\Models\Item;
use App\Models\Uom;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Item>
 */
class ItemFactory extends Factory
{
    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'company_id' => fn (): int => Company::current()->id,
            'sku' => fake()->unique()->bothify('SKU-#####'),
            'name' => ucfirst(fake()->word()).' '.fake()->word(),
            'item_class' => ItemClass::RawMaterial,
            'base_uom_id' => fn (): int => self::unitId('pcs'),
            'tracking' => Tracking::None,
        ];
    }

    /** Lot-tracked; with $expiry the lots need an expiry date. */
    public function lotTracked(bool $expiry = false): static
    {
        return $this->state(fn (array $attributes) => ['tracking' => Tracking::Lot, 'has_expiry' => $expiry]);
    }

    public function serialTracked(): static
    {
        return $this->state(fn (array $attributes) => ['tracking' => Tracking::Serial]);
    }

    public function inUnit(Uom $uom): static
    {
        return $this->state(fn (array $attributes) => ['base_uom_id' => $uom->id]);
    }

    /** Id of a bootstrapped reference unit (pcs, kg, L, m). */
    public static function unitId(string $symbol): int
    {
        $company = Company::current();
        $id = Uom::query()->where('company_id', $company->id)->where('symbol', $symbol)->value('id');

        if ($id === null) {
            app(InventoryBootstrapper::class)->ensureForCompany($company);
            $id = Uom::query()->where('company_id', $company->id)->where('symbol', $symbol)->valueOrFail('id');
        }

        return (int) $id;
    }
}
