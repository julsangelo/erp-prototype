<?php

namespace Tests\Feature\Inventory;

use App\Inventory\AccountResolver;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\PostingService;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemUomConversion;
use App\Models\Location;
use App\Models\StockMove;
use App\Models\Uom;
use App\Models\Warehouse;
use Database\Factories\ItemFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostingRulesTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
        $this->setUpInventory();
    }

    public function test_a_receipt_raises_on_hand_and_the_moving_average(): void
    {
        $item = Item::factory()->create();

        $first = $this->receive($item, '10', '100');
        $this->receive($item, '10', '120');

        $this->assertSame(DocumentStatus::Posted, $first->status);
        $this->assertStringStartsWith('GR-'.now()->year.'-', $first->number);
        $this->assertSame('20.0000', $this->onHand($item));
        $valuation = $this->valuation($item);
        $this->assertSame('20.0000', $valuation->qty_on_hand);
        $this->assertSame('2200.0000', $valuation->total_value);
        $this->assertSame('110.000000', $valuation->average_cost);
        $this->assertSame('110.000000', $item->fresh()?->average_cost);

        $move = StockMove::query()->where('document_id', $first->id)->sole();
        $this->assertSame(Location::system(LocationType::Supplier)->id, $move->from_location_id);
        $this->assertSame('1000.0000', $move->total_cost);
        $this->assertSame(2, CostLayer::query()->where('item_id', $item->id)->count());
        $this->assertDatabaseHas('inventory_journal_entries', [
            'stock_document_id' => $first->id, 'debit_account' => '1150', 'credit_account' => '2110', 'amount' => '1000.0000', 'status' => 'pending',
        ]);
        $this->assertDatabaseHas('activity_log', ['event' => 'stock_document.posted', 'subject_id' => $first->id]);
    }

    public function test_the_line_unit_cost_is_per_line_unit(): void
    {
        $item = Item::factory()->create();
        $case = $this->caseOf($item, '24');

        $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $case->id, 'to_location_id' => $this->stock->id, 'unit_cost' => '240',
        ]]));

        $this->assertSame('48.0000', $this->onHand($item));
        $this->assertSame('10.000000', $this->valuation($item)->average_cost);
        $this->assertSame('480.0000', $this->valuation($item)->total_value);
    }

    public function test_a_delivery_lowers_on_hand_at_average_cost_and_writes_cogs(): void
    {
        $category = ItemCategory::factory()->create(['inventory_account' => '1140', 'cogs_account' => '5100']);
        $item = Item::factory()->create(['category_id' => $category->id]);
        $this->receive($item, '10', '100');
        $this->receive($item, '10', '130');

        $delivery = $this->deliver($item, '5');

        $this->assertStringStartsWith('GI-', $delivery->number);
        $this->assertSame('15.0000', $this->onHand($item));
        $move = StockMove::query()->where('document_id', $delivery->id)->sole();
        $this->assertSame('115.000000', $move->unit_cost);
        $this->assertSame('575.0000', $move->total_cost);
        $this->assertSame(Location::system(LocationType::Customer)->id, $move->to_location_id);
        $this->assertSame('1725.0000', $this->valuation($item)->total_value);
        $this->assertSame('115.000000', $this->valuation($item)->average_cost);
        $this->assertDatabaseHas('inventory_journal_entries', [
            'stock_document_id' => $delivery->id, 'debit_account' => '5100', 'credit_account' => '1140', 'amount' => '575.0000',
        ]);
        $this->assertSame('5.0000', CostLayer::query()->where('item_id', $item->id)->orderBy('id')->firstOrFail()->qty_remaining);
    }

    public function test_delivering_everything_forces_the_value_to_zero(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '3', '10');
        $this->receive($item, '3', '10.01');

        $this->deliver($item, '6');

        $this->assertSame('0.0000', $this->valuation($item)->qty_on_hand);
        $this->assertSame('0.0000', $this->valuation($item)->total_value);
    }

    public function test_a_transfer_moves_quantity_and_value_without_a_journal(): void
    {
        $item = Item::factory()->create();
        $bin = $this->secondLocation();
        $this->receive($item, '10', '50');

        $transfer = $this->postDocument($this->draft(DocumentType::Transfer, [[
            'item_id' => $item->id, 'qty' => '4', 'uom_id' => $item->base_uom_id,
        ]], ['from_location_id' => $this->stock->id, 'to_location_id' => $bin->id]));

        $this->assertSame(DocumentStatus::Posted, $transfer->status);
        $this->assertSame('6.0000', $this->onHand($item));
        $this->assertSame('4.0000', $this->onHand($item, $bin));
        $this->assertDatabaseHas('stock_balances', ['item_id' => $item->id, 'location_id' => $bin->id, 'value' => '200.0000']);
        $this->assertDatabaseHas('stock_balances', ['item_id' => $item->id, 'location_id' => $this->stock->id, 'value' => '300.0000']);
        $this->assertSame(0, InventoryJournalEntry::query()->where('stock_document_id', $transfer->id)->count());
        $this->assertSame('500.0000', $this->valuation($item)->total_value);
    }

    public function test_a_two_step_transfer_waits_in_transit_until_received(): void
    {
        $this->features(on: [Feature::TwoStepTransfers]);
        $item = Item::factory()->create();
        $other = Warehouse::factory()->create(['code' => 'CEB']);
        $destination = $this->secondLocation($other, 'CEB/STOCK');
        $transit = Location::system(LocationType::Transit);
        $this->receive($item, '10', '50');

        $transfer = $this->postDocument($this->draft(DocumentType::Transfer, [[
            'item_id' => $item->id, 'qty' => '4', 'uom_id' => $item->base_uom_id,
        ]], ['from_location_id' => $this->stock->id, 'to_location_id' => $destination->id]));

        $this->assertSame(DocumentStatus::InTransit, $transfer->status);
        $this->assertSame('4.0000', $this->onHand($item, $transit));
        $this->assertSame('0.0000', $this->onHand($item, $destination));

        $received = app(PostingService::class)->receive($transfer, $this->clerk, 'receive-1');

        $this->assertSame(DocumentStatus::Posted, $received->status);
        $this->assertSame('0.0000', $this->onHand($item, $transit));
        $this->assertSame('4.0000', $this->onHand($item, $destination));
        $this->assertDatabaseHas('stock_balances', ['location_id' => $transit->id, 'value' => '0.0000']);
        $this->assertDatabaseHas('stock_balances', ['location_id' => $destination->id, 'value' => '200.0000']);
        $this->assertSame(2, StockMove::query()->where('document_id', $transfer->id)->count());
        $this->assertSame(0, InventoryJournalEntry::query()->where('stock_document_id', $transfer->id)->count());
    }

    public function test_adjustment_gains_and_losses(): void
    {
        $this->features(off: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');

        $adjustment = $this->postDocument($this->draft(DocumentType::Adjustment, [
            ['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id, 'direction' => 'gain', 'unit_cost' => '26'],
            ['item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'direction' => 'loss'],
        ], ['to_location_id' => $this->stock->id]));

        $this->assertStringStartsWith('AJ-', $adjustment->number);
        $this->assertSame('13.0000', $this->onHand($item));
        $adjustmentLocation = Location::system(LocationType::Adjustment);
        $moves = StockMove::query()->where('document_id', $adjustment->id)->orderBy('id')->get();
        $this->assertSame($adjustmentLocation->id, $moves[0]->from_location_id);
        $this->assertSame($adjustmentLocation->id, $moves[1]->to_location_id);
        $this->assertSame('22.000000', $moves[1]->unit_cost);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $adjustment->id, 'debit_account' => '1150', 'credit_account' => '5190', 'amount' => '130.0000']);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $adjustment->id, 'debit_account' => '5190', 'credit_account' => '1150', 'amount' => '44.0000']);
    }

    public function test_scrap_writes_off_to_the_loss_account(): void
    {
        $this->features(off: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');

        $scrap = $this->postDocument($this->draft(DocumentType::Scrap, [[
            'item_id' => $item->id, 'qty' => '3', 'uom_id' => $item->base_uom_id,
        ]], ['from_location_id' => $this->stock->id]));

        $this->assertStringStartsWith('SC-', $scrap->number);
        $this->assertSame('7.0000', $this->onHand($item));
        $this->assertSame(Location::system(LocationType::Scrap)->id, StockMove::query()->where('document_id', $scrap->id)->sole()->to_location_id);
        $this->assertDatabaseHas('inventory_journal_entries', ['stock_document_id' => $scrap->id, 'debit_account' => '5191', 'credit_account' => '1150', 'amount' => '60.0000']);
    }

    public function test_adjustments_need_approval_when_the_feature_is_on(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '20');
        $scrap = $this->draft(DocumentType::Scrap, [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id]], ['from_location_id' => $this->stock->id]);

        $this->expectExceptionMessage('need approval');

        $this->postDocument($scrap);
    }

    public function test_negative_stock_is_refused_by_default(): void
    {
        $item = Item::factory()->create(['sku' => 'FLOUR-1']);
        $this->receive($item, '3', '10');

        try {
            $this->deliver($item, '5');
            $this->fail('Negative stock was allowed.');
        } catch (InsufficientStockException $exception) {
            $this->assertSame('Not enough stock of FLOUR-1 in MAIN/STOCK: 3 pcs available, 5 pcs requested.', $exception->getMessage());
            $this->assertSame('lines.0.qty', $exception->field());
        }

        $this->assertSame('3.0000', $this->onHand($item));
    }

    public function test_negative_stock_is_allowed_only_for_untracked_items_when_the_feature_is_on(): void
    {
        $this->features(on: [Feature::NegativeStock]);
        $item = Item::factory()->create();
        $this->receive($item, '3', '10');

        $this->deliver($item, '5');

        $this->assertSame('-2.0000', $this->onHand($item));

        $lotItem = Item::factory()->lotTracked()->create();
        $receipt = $this->receive($lotItem, '3', '10', null, 'L-1');
        $lotId = (int) $receipt->lines()->value('lot_id');

        $this->expectException(InsufficientStockException::class);
        $this->deliver($lotItem, '5', null, $lotId);
    }

    public function test_the_second_of_two_documents_taking_the_last_units_fails_and_writes_nothing(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '5', '10');
        $first = $this->deliveryDraft($item, '5');
        $second = $this->deliveryDraft($item, '5');

        $this->postDocument($first);

        try {
            $this->postDocument($second, $this->manager);
            $this->fail('Both documents took the last units.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('0 pcs available, 5 pcs requested', $exception->getMessage());
        }

        $this->assertSame(DocumentStatus::Draft, $second->fresh()?->status);
        $this->assertSame(0, StockMove::query()->where('document_id', $second->id)->count());
        $this->assertSame(0, InventoryJournalEntry::query()->where('stock_document_id', $second->id)->count());
        $this->assertDatabaseMissing('posting_requests', ['stock_document_id' => $second->id]);
        $this->assertSame('0.0000', $this->onHand($item));
    }

    public function test_the_availability_check_reads_the_balance_row_at_posting_time(): void
    {
        // SQLite ignores lockForUpdate; this proves the check uses the row read inside the posting
        // transaction rather than anything captured when the document was created.
        $item = Item::factory()->create();
        $this->receive($item, '5', '10');
        $delivery = $this->deliveryDraft($item, '5');

        DB::table('stock_balances')
            ->where('item_id', $item->id)
            ->where('location_id', $this->stock->id)
            ->update(['qty_on_hand' => '3.0000']);

        try {
            $this->postDocument($delivery);
            $this->fail('The post used a stale balance.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('3 pcs available, 5 pcs requested', $exception->getMessage());
        }

        DB::table('stock_balances')
            ->where('item_id', $item->id)
            ->where('location_id', $this->stock->id)
            ->update(['qty_on_hand' => '8.0000']);

        $this->postDocument($delivery);

        $this->assertSame('3.0000', $this->onHand($item));
    }

    public function test_the_same_idempotency_key_posts_once(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '5',
        ]]);

        $first = $this->postDocument($receipt, null, 'same-key');
        $second = $this->postDocument($receipt, null, 'same-key');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StockMove::query()->where('document_id', $receipt->id)->count());
        $this->assertSame(1, InventoryJournalEntry::query()->where('stock_document_id', $receipt->id)->count());
        $this->assertSame('10.0000', $this->onHand($item));
        $this->assertDatabaseCount('posting_requests', 1);
    }

    public function test_quarantined_lots_are_not_available_for_delivery(): void
    {
        $this->features(on: [Feature::QualityHold]);
        $item = Item::factory()->lotTracked()->create(['qc_required' => true]);
        $receipt = $this->receive($item, '10', '10', null, 'QC-1');
        $lotId = (int) $receipt->lines()->value('lot_id');

        $this->assertDatabaseHas('lots', ['id' => $lotId, 'qc_status' => 'quarantine']);

        try {
            $this->deliver($item, '1', null, $lotId);
            $this->fail('A quarantined lot was delivered.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('0 pcs available', $exception->getMessage());
            $this->assertStringContainsString('quality hold', $exception->getMessage());
        }

        $this->features(off: [Feature::AdjustmentApproval]);
        $this->postDocument($this->draft(DocumentType::Scrap, [[
            'item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id, 'lot_id' => $lotId,
        ]], ['from_location_id' => $this->stock->id]));

        $this->assertSame('9.0000', $this->onHand($item, null, $lotId));
    }

    public function test_stock_in_a_quarantine_location_is_not_available_for_delivery(): void
    {
        $item = Item::factory()->create();
        $qc = Location::factory()->quarantine()->create(['warehouse_id' => $this->stock->warehouse_id, 'code' => 'MAIN/QC']);
        $this->receive($item, '10', '10', $qc);

        $this->expectException(InsufficientStockException::class);

        $this->deliver($item, '1', $qc);
    }

    public function test_costing_and_base_unit_lock_after_the_first_move(): void
    {
        $item = Item::factory()->create();
        $this->assertNull($item->costing_locked_at);

        $this->receive($item, '1', '1');

        $item->refresh();
        $this->assertNotNull($item->costing_locked_at);
        $this->assertNotNull($item->base_uom_locked_at);

        $this->actingAs($this->manager)
            ->put(route('inventory.items.update', $item), [
                ...$this->itemPayload($item),
                'base_uom_id' => ItemFactory::unitId('kg'),
                'tracking' => 'lot',
            ])
            ->assertSessionHasErrors(['base_uom_id', 'tracking']);

        $this->actingAs($this->manager)
            ->put(route('inventory.items.update', $item), [...$this->itemPayload($item), 'name' => 'Renamed'])
            ->assertSessionHasNoErrors();

        $this->assertSame('Renamed', $item->fresh()?->name);
    }

    public function test_stock_moves_cannot_be_updated_or_deleted(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '1', '1');
        $move = StockMove::query()->where('document_id', $receipt->id)->sole();

        try {
            $move->update(['qty_base' => '2']);
            $this->fail('A stock move was updated.');
        } catch (\LogicException) {
            $this->assertSame('1.0000', $move->fresh()?->qty_base);
        }

        $this->expectException(\LogicException::class);
        $move->delete();
    }

    public function test_journal_accounts_follow_category_parent_and_company_defaults(): void
    {
        $parent = ItemCategory::factory()->create(['inventory_account' => '1140', 'grni_account' => '2111']);
        $child = ItemCategory::factory()->create(['parent_id' => $parent->id, 'grni_account' => '2112']);
        $item = Item::factory()->create(['category_id' => $child->id]);
        $resolver = app(AccountResolver::class);

        $this->assertSame(['code' => '1140', 'source' => 'parent'], $resolver->for($item, 'inventory'));
        $this->assertSame(['code' => '2112', 'source' => 'category'], $resolver->for($item, 'grni'));
        $this->assertSame(['code' => '5100', 'source' => 'company'], $resolver->for($item, 'cogs'));
    }

    /** @return array<string, mixed> */
    private function itemPayload(Item $item): array
    {
        return [
            'sku' => $item->sku,
            'name' => $item->name,
            'type' => $item->type->value,
            'item_class' => $item->item_class->value,
            'base_uom_id' => $item->base_uom_id,
            'tracking' => $item->tracking->value,
            'removal_strategy' => $item->removal_strategy->value,
            'costing_method' => $item->costing_method->value,
        ];
    }

    private function caseOf(Item $item, string $factor): Uom
    {
        $case = Uom::query()->create([
            'company_id' => $item->company_id,
            'category_id' => Uom::query()->findOrFail($item->base_uom_id)->category_id,
            'name' => 'Case',
            'symbol' => 'case',
            'ratio' => '1',
            'rounding_precision' => 0,
        ]);
        ItemUomConversion::query()->create([
            'company_id' => $item->company_id, 'item_id' => $item->id, 'uom_id' => $case->id, 'factor_to_base' => $factor,
        ]);

        return $case;
    }
}
