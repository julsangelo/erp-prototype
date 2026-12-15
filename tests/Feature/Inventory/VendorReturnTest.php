<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\PostingService;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Location;
use App\Models\StockDocument;
use App\Models\StockMove;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class VendorReturnTest extends TestCase
{
    use InventoryTestHelpers, LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->installLegacyAccountColumns();
        $this->setUpInventory();
    }

    public function test_a_vendor_return_posts_from_a_quarantine_location_at_the_average_cost(): void
    {
        $item = Item::factory()->create();
        $qc = Location::factory()->quarantine()->create(['warehouse_id' => $this->stock->warehouse_id, 'code' => 'MAIN/QC']);
        $this->receive($item, '10', '10', $qc);
        $this->receive($item, '10', '20');

        $return = $this->postDocument($this->vendorReturn($item, '4', '10', $qc));

        $this->assertSame(DocumentStatus::Posted, $return->status);
        $this->assertStringStartsWith('RV-'.now()->year.'-', $return->number);
        $this->assertSame('6.0000', $this->onHand($item, $qc));
        $this->assertSame('10.0000', $this->onHand($item));

        $move = StockMove::query()->where('document_id', $return->id)->sole();
        $this->assertSame($qc->id, $move->from_location_id);
        $this->assertSame(Location::system(LocationType::Supplier)->id, $move->to_location_id);
        $this->assertSame('15.000000', $move->unit_cost);
        $this->assertSame('60.0000', $move->total_cost);

        // The remaining stock keeps its average.
        $valuation = $this->valuation($item);
        $this->assertSame('16.0000', $valuation->qty_on_hand);
        $this->assertSame('240.0000', $valuation->total_value);
        $this->assertSame('15.000000', $valuation->average_cost);

        // Outbound consumes cost layers oldest-first.
        $this->assertSame(['6.0000', '10.0000'], CostLayer::query()->where('item_id', $item->id)->orderBy('id')->pluck('qty_remaining')->all());
    }

    public function test_a_return_below_valuation_debits_purchase_price_variance(): void
    {
        $category = ItemCategory::factory()->create(['inventory_account' => '1140']);
        $item = Item::factory()->create(['category_id' => $category->id]);
        $this->receive($item, '10', '10');
        $this->receive($item, '10', '20');

        $return = $this->postDocument($this->vendorReturn($item, '4', '10'));

        $this->assertSame([
            ['2110', '1140', '40.0000'],
            ['5180', '1140', '20.0000'],
        ], $this->journalOf($return));
        $this->assertJournalBalances($return, grni: '40.0000', inventory: '60.0000', ppv: '20.0000');
    }

    public function test_a_return_above_valuation_credits_purchase_price_variance(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');

        $return = $this->postDocument($this->vendorReturn($item, '5', '12'));

        $this->assertSame([
            ['2110', '1150', '50.0000'],
            ['2110', '5180', '10.0000'],
        ], $this->journalOf($return));
        $this->assertJournalBalances($return, grni: '60.0000', inventory: '50.0000', ppv: '-10.0000');
        $this->assertSame('10.000000', $this->valuation($item)->average_cost);
    }

    public function test_a_standard_cost_item_leaves_at_standard_and_the_difference_goes_to_ppv(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($item, '10', '12');

        $return = $this->postDocument($this->vendorReturn($item, '4', '12'));

        $this->assertSame([
            ['2110', '1150', '40.0000'],
            ['2110', '5180', '8.0000'],
        ], $this->journalOf($return));
        $this->assertJournalBalances($return, grni: '48.0000', inventory: '40.0000', ppv: '-8.0000');
        $this->assertSame('10.000000', $this->valuation($item)->average_cost);
    }

    public function test_a_blank_return_cost_uses_the_valuation_cost_and_writes_no_variance(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');

        $return = $this->postDocument($this->vendorReturn($item, '5', null));

        $this->assertSame([['2110', '1150', '50.0000']], $this->journalOf($return));
        $this->assertSame(0, InventoryJournalEntry::query()->where('stock_document_id', $return->id)
            ->where(fn ($query) => $query->where('debit_account', '5180')->orWhere('credit_account', '5180'))->count());
    }

    public function test_returning_more_than_on_hand_is_refused(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '3', '10');
        $return = $this->vendorReturn($item, '5', '10');

        try {
            $this->postDocument($return);
            $this->fail('A vendor return took more stock than is on hand.');
        } catch (InsufficientStockException $exception) {
            $this->assertStringContainsString('3 pcs available, 5 pcs requested', $exception->getMessage());
        }

        $this->assertSame(DocumentStatus::Draft, $return->fresh()?->status);
        $this->assertSame(0, StockMove::query()->where('document_id', $return->id)->count());
        $this->assertSame(0, InventoryJournalEntry::query()->where('stock_document_id', $return->id)->count());
        $this->assertSame('3.0000', $this->onHand($item));
    }

    public function test_a_return_on_or_before_the_freeze_needs_backdate_permission(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->toDateString();
        $settings->save();
        $return = $this->vendorReturn($item, '2', '10');

        try {
            $this->postDocument($return);
            $this->fail('A vendor return was posted inside the frozen period.');
        } catch (PostingDateException $exception) {
            $this->assertStringContainsString('stock freeze', $exception->getMessage());
        }

        $this->assertSame(0, StockMove::query()->where('document_id', $return->id)->count());

        $backdater = $this->userWith(['inventory.items.view', 'inventory.documents.post', 'inventory.backdate']);
        $this->assertSame(DocumentStatus::Posted, $this->postDocument($return, $backdater)->status);
    }

    public function test_the_same_idempotency_key_posts_a_return_once(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $return = $this->vendorReturn($item, '4', '8');

        $first = $this->postDocument($return, null, 'rv-key');
        $second = $this->postDocument($return, null, 'rv-key');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, StockMove::query()->where('document_id', $return->id)->count());
        $this->assertSame(2, InventoryJournalEntry::query()->where('stock_document_id', $return->id)->count());
        $this->assertSame('6.0000', $this->onHand($item));
        $this->assertSame(1, DB::table('posting_requests')->where('stock_document_id', $return->id)->count());
    }

    public function test_reversing_a_return_puts_the_stock_back_and_reverses_the_journal(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $this->receive($item, '10', '20');
        $return = $this->postDocument($this->vendorReturn($item, '4', '10'));

        $reversal = app(PostingService::class)->reverse($return, $this->manager, (string) Str::uuid());

        $this->assertSame(DocumentType::VendorReturn, $reversal->doc_type);
        $this->assertSame($return->number.'-R', $reversal->number);
        $this->assertSame($reversal->id, $return->fresh()?->reversed_by_id);
        $this->assertSame('20.0000', $this->onHand($item));
        $valuation = $this->valuation($item);
        $this->assertSame('300.0000', $valuation->total_value);
        $this->assertSame('15.000000', $valuation->average_cost);
        $this->assertSame([
            ['1150', '2110', '40.0000'],
            ['1150', '5180', '20.0000'],
        ], $this->journalOf($reversal));

        // Original + reversal net to zero on every account.
        foreach (['2110', '1150', '5180'] as $account) {
            $this->assertTrue($this->net([$return->id, $reversal->id], $account)->isZero(), "Account {$account} does not net to zero.");
        }
    }

    public function test_a_lot_tracked_item_returns_from_the_chosen_lot(): void
    {
        $item = Item::factory()->lotTracked()->create();
        $receipt = $this->receive($item, '10', '10', null, 'L-1');
        $lotId = (int) $receipt->lines()->value('lot_id');

        try {
            $this->postDocument($this->vendorReturn($item, '2', '10'));
            $this->fail('A lot-tracked return was posted without a lot.');
        } catch (StockRuleException $exception) {
            $this->assertSame("Select the lot of {$item->sku} to move.", $exception->getMessage());
        }

        $return = $this->postDocument($this->vendorReturn($item, '3', '10', null, $lotId));

        $this->assertSame('7.0000', $this->onHand($item, null, $lotId));
        $this->assertSame($lotId, StockMove::query()->where('document_id', $return->id)->value('lot_id'));
    }

    public function test_lines_work_without_the_purchase_order_link_column(): void
    {
        if (Schema::hasColumn('stock_document_lines', 'purchase_order_line_id')) {
            $this->markTestSkipped('The Purchasing module is installed: its migration adds the purchase order link column.');
        }

        $item = Item::factory()->create();
        $this->receive($item, '10', '10');

        $draft = $this->draft(DocumentType::VendorReturn, [[
            'item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10', 'purchase_order_line_id' => 601,
        ]], ['from_location_id' => $this->stock->id], $this->manager);
        $lineId = (int) $draft->lines()->value('id');

        $this->actingAs($this->manager)->put(route('inventory.documents.update', $draft), [
            'posting_date' => now()->toDateString(),
            'from_location_id' => $this->stock->id,
            'lines' => [['id' => $lineId, 'item_id' => $item->id, 'qty' => '3', 'uom_id' => $item->base_uom_id, 'unit_cost' => '10']],
        ])->assertSessionHasNoErrors();

        $posted = $this->postDocument($draft);
        $reversal = app(PostingService::class)->reverse($posted, $this->manager, (string) Str::uuid());

        $this->assertSame('10.0000', $this->onHand($item));
        $this->assertSame(DocumentStatus::Posted, $reversal->status);
    }

    public function test_the_inventory_screens_list_vendor_returns_but_do_not_create_them(): void
    {
        $this->withoutVite();
        $item = Item::factory()->create();
        $this->receive($item, '10', '10');
        $return = $this->vendorReturn($item, '1', '10');

        $this->actingAs($this->manager)->get(route('inventory.documents.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('types', fn ($types): bool => collect($types)->contains('value', 'vendor_return')));

        $this->actingAs($this->manager)->get(route('inventory.documents.index', ['type' => 'vendor_return']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('filters.type', 'vendor_return')
                ->has('documents.data', 1)
                ->where('documents.data.0.type_label', 'Return to vendor'));

        $this->actingAs($this->manager)->get(route('inventory.documents.create', ['type' => 'vendor_return']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('type', 'receipt')
                ->where('types', fn ($types): bool => ! collect($types)->contains('value', 'vendor_return')));

        $this->actingAs($this->manager)->get(route('inventory.documents.show', $return))
            ->assertInertia(fn (Assert $page) => $page
                ->where('type', 'vendor_return')
                ->where('types', fn ($types): bool => collect($types)->contains('label', 'Return to vendor')));

        $this->actingAs($this->manager)->post(route('inventory.documents.store'), [
            'doc_type' => 'vendor_return',
            'posting_date' => now()->toDateString(),
            'from_location_id' => $this->stock->id,
            'lines' => [['item_id' => $item->id, 'qty' => '1', 'uom_id' => $item->base_uom_id]],
        ])->assertSessionHasErrors('doc_type');

        $this->actingAs($this->manager)->get(route('inventory.movements.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('types', fn ($types): bool => collect($types)->contains('value', 'vendor_return')));
    }

    private function vendorReturn(Item $item, string $qty, ?string $unitCost, ?Location $from = null, ?int $lotId = null): StockDocument
    {
        return $this->draft(DocumentType::VendorReturn, [[
            'item_id' => $item->id,
            'qty' => $qty,
            'uom_id' => $item->base_uom_id,
            'lot_id' => $lotId,
            'unit_cost' => $unitCost,
        ]], ['from_location_id' => ($from ?? $this->stock)->id, 'partner_name' => 'Golden Grains'], $this->manager);
    }

    /** @return list<array{0: string, 1: string, 2: string}> debit, credit, amount in id order */
    private function journalOf(StockDocument $document): array
    {
        return InventoryJournalEntry::query()->where('stock_document_id', $document->id)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, (string) $entry->amount])
            ->values()->all();
    }

    /** Net debit (positive) or credit (negative) of an account over the documents' journal entries. */
    private function net(array $documentIds, string $account): BigDecimal
    {
        $net = BigDecimal::zero();

        foreach (InventoryJournalEntry::query()->whereIn('stock_document_id', $documentIds)->get() as $entry) {
            if ($entry->debit_account === $account) {
                $net = $net->plus($entry->amount);
            }

            if ($entry->credit_account === $account) {
                $net = $net->minus($entry->amount);
            }
        }

        return $net;
    }

    /** Dr GRNI = return cost, Cr Inventory = valuation (= move cost), PPV takes the difference; debits = credits. */
    private function assertJournalBalances(StockDocument $document, string $grni, string $inventory, string $ppv): void
    {
        $entries = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->get();
        $this->assertTrue($entries->every(fn (InventoryJournalEntry $entry): bool => $entry->stock_move_id !== null));
        $inventoryAccount = $entries->first()?->credit_account ?? '1150';

        $this->assertTrue($this->net([$document->id], '2110')->isEqualTo($grni));
        $this->assertTrue($this->net([$document->id], $inventoryAccount)->negated()->isEqualTo($inventory));
        $this->assertTrue($this->net([$document->id], '5180')->isEqualTo($ppv));
        $this->assertTrue(BigDecimal::of($grni)->plus($ppv)->isEqualTo($inventory));
        $this->assertSame($inventory, StockMove::query()->where('document_id', $document->id)->sole()->total_cost);
    }
}
