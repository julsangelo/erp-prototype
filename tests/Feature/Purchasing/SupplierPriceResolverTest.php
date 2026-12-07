<?php

namespace Tests\Feature\Purchasing;

use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\Uom;
use App\Purchasing\Enums\RecordStatus;
use App\Purchasing\SupplierPriceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SupplierPriceResolverTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Supplier $supplier;

    private Item $item;

    private Uom $uom;

    protected function setUp(): void
    {
        parent::setUp();

        $this->supplier = Supplier::factory()->create();
        $this->item = Item::factory()->create(['is_purchasable' => true]);
        $this->uom = Uom::query()->findOrFail($this->item->base_uom_id);
    }

    public function test_the_lowest_valid_price_with_a_reached_minimum_wins(): void
    {
        $this->price('68.50', '100', '2026-01-01', '2026-12-31');
        $this->price('66.00', '500', '2026-01-01', null);
        $this->price('70.00', '0', '2026-01-01', null);

        $best = fn (string $qty): ?string => app(SupplierPriceResolver::class)
            ->bestPrice($this->supplier, $this->item, $this->uom, $qty, CarbonImmutable::parse('2026-06-15'))?->unit_price;

        $this->assertSame('70.000000', $best('50'));
        $this->assertSame('68.500000', $best('100'));
        $this->assertSame('68.500000', $best('499.9999'));
        $this->assertSame('66.000000', $best('500'));
        $this->assertSame('66.000000', $best('10000'));
    }

    public function test_prices_outside_their_validity_are_ignored(): void
    {
        $this->price('50.00', '0', '2026-03-01', '2026-03-31');
        $this->price('60.00', '0', '2026-01-01', null);

        $resolve = fn (string $date): ?string => app(SupplierPriceResolver::class)
            ->bestPrice($this->supplier, $this->item, $this->uom, '1', CarbonImmutable::parse($date))?->unit_price;

        $this->assertSame('60.000000', $resolve('2026-02-28'));
        $this->assertSame('50.000000', $resolve('2026-03-01'));
        $this->assertSame('50.000000', $resolve('2026-03-31'));
        $this->assertSame('60.000000', $resolve('2026-04-01'));
        $this->assertNull($resolve('2025-12-31'));
    }

    public function test_archived_prices_other_units_other_suppliers_and_other_items_are_ignored(): void
    {
        $this->price('10.00', '0', '2026-01-01', null, ['status' => RecordStatus::Archived]);
        $this->price('11.00', '0', '2026-01-01', null, ['uom_id' => Uom::factory()->create()->id]);
        $other = new SupplierPrice(['item_id' => $this->item->id, 'uom_id' => $this->uom->id, 'unit_price' => '5', 'valid_from' => '2026-01-01']);
        $other->company_id = Company::current()->id;
        $other->supplier_id = Supplier::factory()->create()->id;
        $other->save();

        $resolver = app(SupplierPriceResolver::class);
        $date = CarbonImmutable::parse('2026-06-15');

        $this->assertNull($resolver->bestPrice($this->supplier, $this->item, $this->uom, '1', $date));
        $this->assertNull($resolver->bestPrice($this->supplier, Item::factory()->create(), $this->uom, '1', $date));
    }

    /** @param  array<string, mixed>  $extra */
    private function price(string $price, string $minQty, string $from, ?string $to, array $extra = []): SupplierPrice
    {
        $row = new SupplierPrice([
            'item_id' => $this->item->id,
            'uom_id' => $this->uom->id,
            'min_qty' => $minQty,
            'unit_price' => $price,
            'valid_from' => $from,
            'valid_to' => $to,
        ]);
        $row->company_id = Company::current()->id;
        $row->supplier_id = $this->supplier->id;

        foreach ($extra as $key => $value) {
            $row->{$key} = $value;
        }

        $row->save();

        return $row;
    }
}
