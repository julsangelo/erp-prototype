<?php

namespace Tests\Feature\Purchasing;

use App\Models\ActivityLog;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class SupplierPriceListTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_a_buyer_adds_edits_and_archives_a_price(): void
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $supplier = Supplier::factory()->create();
        $item = Item::factory()->create(['is_purchasable' => true]);

        $this->actingAs($buyer)->post(route('purchasing.suppliers.prices.store', $supplier), [
            'item_id' => $item->id,
            'supplier_sku' => ' DF-PUREE-20 ',
            'uom_id' => $item->base_uom_id,
            'min_qty' => '100',
            'unit_price' => '68.5',
            'currency' => 'usd',
            'valid_from' => '2026-01-01',
            'valid_to' => '2026-12-31',
            'lead_time_days' => 5,
        ])->assertSessionHasNoErrors()
            ->assertRedirectToRoute('purchasing.suppliers.show', $supplier)
            ->assertInertiaFlash('message', 'Price added.');

        $price = SupplierPrice::query()->sole();
        $this->assertSame('DF-PUREE-20', $price->supplier_sku);
        $this->assertSame('68.500000', $price->unit_price);
        $this->assertSame('100.0000', $price->min_qty);
        $this->assertSame('PHP', $price->currency, 'multi-currency is off');
        $this->assertSame($buyer->id, $price->created_by);
        $this->assertSame(1, ActivityLog::query()->where('event', 'supplier_price.created')->count());

        $this->put(route('purchasing.supplier-prices.update', $price), [
            'item_id' => $item->id,
            'uom_id' => $item->base_uom_id,
            'unit_price' => '70',
            'valid_from' => '2026-01-01',
        ])->assertSessionHasNoErrors();
        $price->refresh();
        $this->assertSame('70.000000', $price->unit_price);
        $this->assertSame('0.0000', $price->min_qty);
        $this->assertNull($price->valid_to);

        $this->post(route('purchasing.supplier-prices.archive', $price))->assertRedirect();
        $this->assertSame(RecordStatus::Archived, $price->refresh()->status);
    }

    public function test_validation_rejects_bad_dates_units_and_non_purchasable_items(): void
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $supplier = Supplier::factory()->create();
        $item = Item::factory()->create(['is_purchasable' => true]);
        $notBuyable = Item::factory()->create(['is_purchasable' => false]);
        $base = ['item_id' => $item->id, 'uom_id' => $item->base_uom_id, 'unit_price' => '1', 'valid_from' => '2026-05-01'];

        $this->actingAs($buyer);
        $url = route('purchasing.suppliers.prices.store', $supplier);

        $this->post($url, [...$base, 'valid_to' => '2026-04-01'])->assertSessionHasErrors('valid_to');
        $this->post($url, [...$base, 'unit_price' => '-1'])->assertSessionHasErrors('unit_price');
        $this->post($url, [...$base, 'item_id' => $notBuyable->id, 'uom_id' => $notBuyable->base_uom_id])->assertSessionHasErrors('item_id');

        $otherUnit = Uom::factory()->create();
        $this->post($url, [...$base, 'uom_id' => $otherUnit->id])->assertSessionHasErrors('uom_id');

        ItemUomConversion::query()->create([
            'company_id' => $item->company_id, 'item_id' => $item->id, 'uom_id' => $otherUnit->id,
            'factor_to_base' => '12', 'is_purchase' => true, 'is_sales' => false,
        ]);
        $this->post($url, [...$base, 'uom_id' => $otherUnit->id])->assertSessionHasNoErrors();
        $this->assertSame(1, SupplierPrice::query()->count());
    }

    public function test_the_price_list_shows_only_with_the_feature_and_prices_view(): void
    {
        $this->withoutVite();
        $supplier = Supplier::factory()->create();
        $item = Item::factory()->create(['is_purchasable' => true]);
        $price = new SupplierPrice(['item_id' => $item->id, 'uom_id' => $item->base_uom_id, 'unit_price' => '12.5', 'min_qty' => '10', 'valid_from' => '2026-01-01']);
        $price->company_id = $supplier->company_id;
        $price->supplier_id = $supplier->id;
        $price->save();

        $this->actingAs(User::factory()->withRole('buyer')->create())
            ->get(route('purchasing.suppliers.show', $supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('prices', 1)
                ->where('prices.0.unit_price', '12.5')
                ->where('prices.0.min_qty', '10')
                ->has('priceOptions.items', 1));

        // The viewer role can open the supplier but has no prices.view key.
        $this->actingAs(User::factory()->withRole('viewer')->create())
            ->get(route('purchasing.suppliers.show', $supplier))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('prices', null)->where('priceOptions', null));

        // Finance sees prices but cannot edit, so gets no item picker.
        $this->actingAs(User::factory()->withRole('finance')->create())
            ->get(route('purchasing.suppliers.show', $supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('prices', 1)->where('priceOptions', null));

        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::SupplierPriceLists->value => false];
        $settings->save();

        $this->actingAs(User::factory()->withRole('buyer')->create())
            ->get(route('purchasing.suppliers.show', $supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('prices', null));
        $this->post(route('purchasing.supplier-prices.archive', $price))->assertNotFound();
    }

    public function test_viewers_cannot_edit_prices(): void
    {
        $supplier = Supplier::factory()->create();
        $item = Item::factory()->create(['is_purchasable' => true]);

        $this->actingAs(User::factory()->withRole('finance')->create())
            ->post(route('purchasing.suppliers.prices.store', $supplier), [
                'item_id' => $item->id, 'uom_id' => $item->base_uom_id, 'unit_price' => '1', 'valid_from' => '2026-01-01',
            ])->assertForbidden();
    }
}
