<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\FeatureLocks;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\Lot;
use App\Models\Uom;
use App\Models\Warehouse;
use Database\Factories\ItemFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class UomAndLotRulesTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
    }

    public function test_an_item_conversion_turns_a_case_of_24_into_24_pieces(): void
    {
        $item = Item::factory()->create();
        $case = Uom::factory()->sameCategoryAs(Uom::query()->findOrFail($item->base_uom_id), '1')->create(['symbol' => 'case', 'rounding_precision' => 0]);
        ItemUomConversion::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'uom_id' => $case->id, 'factor_to_base' => '24']);

        $this->assertSame('24.0000', app(UomConverter::class)->toBase($item, $case, '1'));
        $this->assertSame('24.0000', $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $case->id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]])->lines()->value('qty_base'));
    }

    public function test_a_category_ratio_is_rounded_half_up_to_the_base_precision(): void
    {
        $base = Uom::factory()->create(['symbol' => 'u-ref', 'ratio' => '1', 'rounding_precision' => 4, 'is_reference' => true]);
        $third = Uom::factory()->sameCategoryAs($base, '0.33333333')->create(['symbol' => 'u-third']);
        $item = Item::factory()->inUnit($base)->create();

        $this->assertSame('5.0000', app(UomConverter::class)->toBase($item, $third, '15'));
    }

    public function test_grams_convert_to_kilograms_and_a_too_small_quantity_is_refused(): void
    {
        $kg = Uom::query()->findOrFail(ItemFactory::unitId('kg'));
        $gram = Uom::factory()->sameCategoryAs($kg, '0.001')->create(['symbol' => 'g', 'rounding_precision' => 0]);
        $item = Item::factory()->inUnit($kg)->create();

        $this->assertSame('1.2500', app(UomConverter::class)->toBase($item, $gram, '1250'));

        $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
            'doc_type' => 'receipt',
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [['item_id' => $item->id, 'qty' => '0.4', 'uom_id' => $gram->id, 'unit_cost' => '1']],
        ])->assertSessionHasErrors(['lines.0.qty' => 'Quantity is too small for g.']);
    }

    public function test_units_of_different_categories_cannot_be_converted(): void
    {
        $item = Item::factory()->create();
        $kg = Uom::query()->findOrFail(ItemFactory::unitId('kg'));

        $this->expectException(UomConversionException::class);

        app(UomConverter::class)->toBase($item, $kg, '1');
    }

    public function test_cross_category_lines_are_refused_on_the_line(): void
    {
        $item = Item::factory()->create();

        $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
            'doc_type' => 'receipt',
            'posting_date' => now()->toDateString(),
            'to_location_id' => $this->stock->id,
            'lines' => [['item_id' => $item->id, 'qty' => '1', 'uom_id' => ItemFactory::unitId('kg'), 'unit_cost' => '1']],
        ])->assertSessionHasErrors('lines.0.uom_id');
    }

    public function test_lot_items_need_a_lot_number_on_receipt(): void
    {
        $item = Item::factory()->lotTracked()->create(['sku' => 'LOT-ITEM']);
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1',
        ]]);

        try {
            $this->postDocument($receipt);
            $this->fail('A lot item was received without a lot.');
        } catch (StockRuleException $exception) {
            $this->assertSame('lines.0.lot_no', $exception->field());
            $this->assertSame('Enter a lot number for LOT-ITEM.', $exception->getMessage());
        }
    }

    public function test_expiring_lot_items_need_an_expiry_date(): void
    {
        $item = Item::factory()->lotTracked(true)->create();
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1', 'lot_no' => 'L-1',
        ]]);

        try {
            $this->postDocument($receipt);
            $this->fail('A lot was received without its expiry date.');
        } catch (StockRuleException $exception) {
            $this->assertSame('lines.0.expiry_date', $exception->field());
        }

        $this->receive($item, '1', '1', null, 'L-2', now()->addMonth()->toDateString());
        $this->assertDatabaseHas('lots', ['item_id' => $item->id, 'lot_no' => 'L-2', 'qc_status' => 'released']);
    }

    public function test_lot_items_need_a_lot_on_delivery(): void
    {
        $item = Item::factory()->lotTracked()->create();
        $this->receive($item, '5', '1', null, 'L-1');

        $this->expectException(StockRuleException::class);

        $this->deliver($item, '1');
    }

    public function test_a_lot_delivery_takes_stock_from_that_lot(): void
    {
        $item = Item::factory()->lotTracked()->create();
        $this->receive($item, '5', '1', null, 'L-1');
        $this->receive($item, '5', '1', null, 'L-2');
        $lot = Lot::query()->where('lot_no', 'L-2')->firstOrFail();

        $this->deliver($item, '2', null, $lot->id);

        $this->assertSame('3.0000', $this->onHand($item, null, $lot->id));
        $this->assertSame('5.0000', $this->onHand($item, null, (int) Lot::query()->where('lot_no', 'L-1')->value('id')));
    }

    public function test_serial_items_take_one_serial_number_per_line(): void
    {
        $item = Item::factory()->serialTracked()->create();
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1', 'serial_no' => 'SN-1',
        ]]);

        try {
            $this->postDocument($receipt);
            $this->fail('Two units were received on one serial number.');
        } catch (StockRuleException $exception) {
            $this->assertSame('lines.0.qty', $exception->field());
        }

        $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1', 'serial_no' => 'SN-1',
        ]]));
        $this->assertDatabaseHas('serials', ['item_id' => $item->id, 'serial_no' => 'SN-1', 'status' => 'in_stock']);
    }

    public function test_feature_locks_follow_the_data(): void
    {
        $locks = app(FeatureLocks::class);
        $this->assertSame([], $locks->locked());

        $item = Item::factory()->lotTracked()->create();
        $this->receive($item, '1', '1', null, 'L-1');
        Warehouse::factory()->create();
        $case = Uom::factory()->create();
        ItemUomConversion::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'uom_id' => $case->id, 'factor_to_base' => '6']);

        $this->assertSame([Feature::MultiWarehouse, Feature::Lots, Feature::MultiUom], $locks->locked());
    }
}
