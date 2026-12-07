<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\PostingService;
use App\Inventory\Valuation\ReceiptRevaluationService;
use App\Inventory\Valuation\RevaluationResult;
use App\Models\ActivityLog;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReceiptRevaluationTest extends TestCase
{
    use InventoryTestHelpers;
    use LazilyRefreshDatabase;

    private const string LC = 'landed_cost';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInventory();
    }

    private function service(): ReceiptRevaluationService
    {
        return app(ReceiptRevaluationService::class);
    }

    private function lineId(StockDocument $receipt): int
    {
        return (int) $receipt->lines()->value('id');
    }

    /** @param  list<array{stock_document_line_id: int, amount: string}>  $allocations */
    private function postRevaluation(array $allocations, ?string $key = null, ?User $by = null, ?CarbonImmutable $date = null, int $sourceId = 7): RevaluationResult
    {
        return $this->service()->post($allocations, '2120', self::LC, $sourceId, $date ?? CarbonImmutable::today(), $by ?? $this->manager, $key ?? (string) Str::uuid());
    }

    public function test_on_hand_only_raises_layer_valuation_balance_and_journals_without_moves(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '100', '10');
        $line = $this->lineId($receipt);
        $moves = StockMove::query()->count();

        $preview = $this->service()->preview([['stock_document_line_id' => $line, 'amount' => '500']]);

        $this->assertCount(1, $preview);
        $this->assertSame($receipt->number, $preview[0]['document_number']);
        $this->assertSame('100.0000', $preview[0]['received_qty']);
        $this->assertSame('100.0000', $preview[0]['on_hand_qty']);
        $this->assertSame('0.0000', $preview[0]['consumed_qty']);
        $this->assertSame('500.0000', $preview[0]['to_inventory']);
        $this->assertSame('0.0000', $preview[0]['to_wip']);
        $this->assertSame('10.000000', $preview[0]['old_unit_cost']);
        $this->assertSame('15.000000', $preview[0]['new_unit_cost']);
        $this->assertSame(0, InventoryJournalEntry::query()->where('source_type', self::LC)->count(), 'preview writes nothing');

        $result = $this->postRevaluation([['stock_document_line_id' => $line, 'amount' => '500']]);

        $this->assertFalse($result->replayed);
        $this->assertSame('500.0000', $result->total);
        $this->assertSame($moves, StockMove::query()->count(), 'no stock moves');
        $valuation = $this->valuation($item);
        $this->assertSame('1500.0000', $valuation->total_value);
        $this->assertSame('15.000000', $valuation->average_cost);
        $this->assertSame('15.000000', $item->refresh()->average_cost);
        $this->assertSame('1500.0000', StockBalance::query()->where('item_id', $item->id)->value('value'));
        $this->assertSame('15.000000', CostLayer::query()->where('item_id', $item->id)->value('unit_cost'));

        $entry = InventoryJournalEntry::query()->where('source_type', self::LC)->sole();
        $this->assertSame(['1150', '2120', '500.0000', 7, null], [$entry->debit_account, $entry->credit_account, $entry->amount, $entry->source_id, $entry->stock_document_id]);
        $this->assertSame([$entry->id], $result->journalEntryIds);
        $this->assertTrue(ActivityLog::query()->where('event', 'inventory.revalued')->exists());
    }

    public function test_on_hand_share_is_spread_across_locations_by_quantity(): void
    {
        $item = Item::factory()->create();
        $second = $this->secondLocation();
        $receipt = $this->receive($item, '100', '10');
        $this->postDocument($this->draft(DocumentType::Transfer, [[
            'item_id' => $item->id, 'qty' => '25', 'uom_id' => $item->base_uom_id,
            'from_location_id' => $this->stock->id, 'to_location_id' => $second->id,
        ]]));

        $this->postRevaluation([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '200']]);

        $this->assertSame('900.0000', StockBalance::query()->where('item_id', $item->id)->where('location_id', $this->stock->id)->value('value'));
        $this->assertSame('300.0000', StockBalance::query()->where('item_id', $item->id)->where('location_id', $second->id)->value('value'));
        $this->assertSame('1200.0000', $this->valuation($item)->total_value);
    }

    public function test_partly_consumed_receipt_splits_between_inventory_wip_and_cogs(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '100', '10');
        $this->deliver($item, '20');
        $this->postDocument($this->draft(DocumentType::ProductionIssue, [[
            'item_id' => $item->id, 'qty' => '30', 'uom_id' => $item->base_uom_id,
            'from_location_id' => $this->stock->id, 'to_location_id' => Location::system(LocationType::Production)->id,
        ]]));

        $preview = $this->service()->preview([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '1000']]);

        $this->assertSame('50.0000', $preview[0]['on_hand_qty']);
        $this->assertSame('50.0000', $preview[0]['consumed_qty']);
        $this->assertSame('500.0000', $preview[0]['to_inventory']);
        $this->assertSame('300.0000', $preview[0]['to_wip']);
        $this->assertSame('200.0000', $preview[0]['to_cogs']);
        $this->assertSame('0.0000', $preview[0]['to_other']);

        $this->postRevaluation([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '1000']]);

        $valuation = $this->valuation($item);
        $this->assertSame('1000.0000', $valuation->total_value);
        $this->assertSame('20.000000', $valuation->average_cost);
        $entries = InventoryJournalEntry::query()->where('source_type', self::LC)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): string => "{$entry->debit_account}/{$entry->credit_account} {$entry->amount}")->all();
        $this->assertSame(['1150/2120 500.0000', '1160/2120 300.0000', '5100/2120 200.0000'], $entries);
    }

    public function test_returns_and_reversals_net_out_of_the_consumption_split_and_scrap_goes_to_other(): void
    {
        $this->features(off: [Feature::AdjustmentApproval]);
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '100', '10');
        $delivery = $this->deliver($item, '40');
        app(PostingService::class)->reverse($delivery, $this->clerk, (string) Str::uuid());
        $this->deliver($item, '10');
        $this->postDocument($this->draft(DocumentType::Scrap, [[
            'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'from_location_id' => $this->stock->id,
        ]], ['reason_code_id' => ReasonCode::query()->where('code', 'DMG')->value('id')]));

        $preview = $this->service()->preview([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '100']]);

        // 80 on hand, 20 consumed: 10 delivered (the reversed 40 net out), 10 scrapped.
        $this->assertSame('80.0000', $preview[0]['on_hand_qty']);
        $this->assertSame('80.0000', $preview[0]['to_inventory']);
        $this->assertSame('10.0000', $preview[0]['to_cogs']);
        $this->assertSame('10.0000', $preview[0]['to_other']);
        $this->assertSame(['5191' => '10.0000'], $preview[0]['other_accounts']);
    }

    public function test_negative_amount_lowers_cost_and_credits_inventory(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '100', '10');

        $this->postRevaluation([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '-200']]);

        $valuation = $this->valuation($item);
        $this->assertSame('800.0000', $valuation->total_value);
        $this->assertSame('8.000000', $valuation->average_cost);
        $this->assertSame('8.000000', CostLayer::query()->where('item_id', $item->id)->value('unit_cost'));
        $entry = InventoryJournalEntry::query()->where('source_type', self::LC)->sole();
        $this->assertSame(['2120', '1150', '200.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
    }

    public function test_negative_amount_cannot_make_the_unit_cost_negative(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '10');

        $this->expectException(StockRuleException::class);
        $this->postRevaluation([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '-150']]);
    }

    public function test_negative_amount_on_a_fully_consumed_receipt_goes_to_cogs_and_keeps_the_spent_layer_cost(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '10');
        $this->deliver($item, '10');

        $this->postRevaluation([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '-150']]);

        $this->assertSame('10.000000', CostLayer::query()->where('item_id', $item->id)->value('unit_cost'));
        $entry = InventoryJournalEntry::query()->where('source_type', self::LC)->sole();
        $this->assertSame(['2120', '5100', '150.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
    }

    public function test_standard_cost_item_sends_the_whole_amount_to_ppv(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $receipt = $this->receive($item, '100', '10');
        $this->deliver($item, '30');
        $before = $this->valuation($item)->total_value;

        $preview = $this->service()->preview([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '300']]);
        $this->assertSame('0.0000', $preview[0]['to_inventory']);
        $this->assertSame('0.0000', $preview[0]['to_cogs']);
        $this->assertSame('300.0000', $preview[0]['to_other']);
        $this->assertSame(['5180' => '300.0000'], $preview[0]['other_accounts']);
        $this->assertSame($preview[0]['old_unit_cost'], $preview[0]['new_unit_cost']);

        $this->postRevaluation([['stock_document_line_id' => $this->lineId($receipt), 'amount' => '300']]);

        $this->assertSame($before, $this->valuation($item)->total_value);
        $this->assertSame('10.000000', $this->valuation($item)->average_cost);
        $entry = InventoryJournalEntry::query()->where('source_type', self::LC)->sole();
        $this->assertSame(['5180', '2120', '300.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
    }

    public function test_the_same_idempotency_key_posts_once(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '100', '10');
        $allocations = [['stock_document_line_id' => $this->lineId($receipt), 'amount' => '500']];

        $first = $this->postRevaluation($allocations, 'lc-key-1');
        $second = $this->postRevaluation($allocations, 'lc-key-1');

        $this->assertTrue($second->replayed);
        $this->assertSame($first->journalEntryIds, $second->journalEntryIds);
        // The replay comes back from a json column: MySQL re-orders object keys, so compare by key, not position.
        $this->assertEquals($first->lines, $second->lines);
        $this->assertSame(1, InventoryJournalEntry::query()->where('source_type', self::LC)->count());
        $this->assertSame('1500.0000', $this->valuation($item)->total_value);

        $this->expectException(DocumentStateException::class);
        $this->postRevaluation($allocations, 'lc-key-1', sourceId: 8);
    }

    public function test_the_stock_freeze_and_future_dates_apply(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => '10', 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '5',
        ]], ['posting_date' => now()->subDays(10)->toDateString()]));
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = CarbonImmutable::today()->subDays(3);
        $settings->save();
        $allocations = [['stock_document_line_id' => $this->lineId($receipt), 'amount' => '10']];

        try {
            $this->postRevaluation($allocations, by: $this->manager, date: CarbonImmutable::today()->subDays(5));
            $this->fail('A frozen date was accepted.');
        } catch (PostingDateException) {
            $this->assertSame(0, InventoryJournalEntry::query()->where('source_type', self::LC)->count());
        }

        try {
            $this->postRevaluation($allocations, date: CarbonImmutable::today()->addDay());
            $this->fail('A future date was accepted.');
        } catch (PostingDateException) {
        }

        $accountant = User::factory()->withRole('accountant')->create();
        $this->postRevaluation($allocations, by: $accountant, date: CarbonImmutable::today()->subDays(5));
        $this->assertSame(1, InventoryJournalEntry::query()->where('source_type', self::LC)->count());
    }

    public function test_only_posted_unreversed_receipt_lines_can_be_revalued(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '10', '5');
        $delivery = $this->deliver($item, '1');

        try {
            $this->service()->preview([['stock_document_line_id' => $this->lineId($delivery), 'amount' => '10']]);
            $this->fail('A delivery line was accepted.');
        } catch (StockRuleException $exception) {
            $this->assertSame('allocations.0.stock_document_line_id', $exception->field());
        }

        $other = Item::factory()->create();
        $reversed = $this->receive($other, '5', '5');
        app(PostingService::class)->reverse($reversed, $this->clerk, (string) Str::uuid());

        $this->expectException(StockRuleException::class);
        $this->service()->preview([
            ['stock_document_line_id' => $this->lineId($receipt), 'amount' => '10'],
            ['stock_document_line_id' => $this->lineId($reversed->refresh()), 'amount' => '10'],
        ]);
    }

    public function test_journal_entries_reconcile_with_the_valuation_after_several_lines(): void
    {
        $a = Item::factory()->create();
        $b = Item::factory()->create();
        $ra = $this->receive($a, '30', '3');
        $rb = $this->receive($b, '7', '11');
        $this->deliver($b, '2');

        $result = $this->postRevaluation([
            ['stock_document_line_id' => $this->lineId($ra), 'amount' => '100'],
            ['stock_document_line_id' => $this->lineId($rb), 'amount' => '33.33'],
            ['stock_document_line_id' => $this->lineId($ra), 'amount' => '-10'],
        ]);

        $this->assertCount(2, $result->lines, 'duplicate lines are merged');
        $this->assertSame('123.3300', $result->total);
        $debits = InventoryJournalEntry::query()->where('source_type', self::LC)->where('debit_account', '!=', '2120')->get()->sum(fn (InventoryJournalEntry $entry): float => (float) $entry->amount);
        $this->assertEqualsWithDelta(123.33, $debits, 0.00001);
        $this->assertSame('180.0000', $this->valuation($a)->total_value);
        $this->assertSame((string) BigDecimal::of('55')->plus($result->lines[1]['to_inventory'])->toScale(4), $this->valuation($b)->total_value);
    }
}
