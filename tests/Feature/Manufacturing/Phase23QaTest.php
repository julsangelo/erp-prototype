<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\CountStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\InventoryReportService;
use App\Inventory\LotTraceService;
use App\Inventory\StockCountService;
use App\Manufacturing\Enums\ReservationStatus;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\ReasonCode;
use App\Models\Reservation;
use App\Models\StockBalance;
use App\Models\StockCount;
use App\Models\StockDocument;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** QA regressions found while reviewing Phases 2 and 3. */
class Phase23QaTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpManufacturing();
    }

    private function submittedCount(Item $item): StockCount
    {
        $counts = app(StockCountService::class);
        $count = $counts->create($this->clerk, ['name' => 'QA', 'count_type' => 'cycle', 'warehouse_id' => (int) $this->stock->warehouse_id]);
        $counts->start($count, $this->clerk);
        $line = $count->lines()->where('item_id', $item->id)->firstOrFail();
        $counts->save($count, $this->clerk, [['id' => $line->id, 'counted_qty' => '9', 'reason_code_id' => (int) ReasonCode::query()->where('code', 'CNT')->value('id')]]);

        return $count;
    }

    public function test_the_submitter_and_the_counter_cannot_approve_their_own_count(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '5');
        $count = $this->submittedCount($item);
        $counts = app(StockCountService::class);
        $submitter = $this->manager;
        $counts->submit($count, $submitter);

        $this->expectException(AuthorizationException::class);
        $counts->approve($count, $submitter, 'k');
    }

    public function test_a_user_who_entered_counts_cannot_approve(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '5');
        $counts = app(StockCountService::class);
        $count = $counts->create($this->clerk, ['name' => 'QA', 'count_type' => 'cycle', 'warehouse_id' => (int) $this->stock->warehouse_id]);
        $counts->start($count, $this->clerk);
        $line = $count->lines()->firstOrFail();
        $counts->save($count, $this->manager, [['id' => $line->id, 'counted_qty' => '9', 'reason_code_id' => (int) ReasonCode::query()->where('code', 'CNT')->value('id')]]);
        $counts->submit($count, $this->clerk);

        $this->expectException(AuthorizationException::class);
        $counts->approve($count, $this->manager, 'k');
    }

    public function test_a_double_click_on_approve_posts_once_and_does_not_error(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '10', '5');
        $count = $this->submittedCount($item);
        $counts = app(StockCountService::class);
        $counts->submit($count, $this->clerk);

        $counts->approve($count, $this->manager, 'k');
        $again = $counts->approve($count, $this->manager, 'k');

        $this->assertSame(CountStatus::Posted, $again->status);
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::CountAdjustment)->count());
        $this->assertSame('9.0000', $this->onHand($item));
    }

    public function test_a_recall_releases_open_reservations_on_the_blocked_lot(): void
    {
        $fg = $this->item('FG-Q', ItemClass::FinishedGood);
        $rm = Item::factory()->lotTracked()->create(['sku' => 'RM-Q', 'item_class' => ItemClass::RawMaterial]);
        $this->receive($rm, '50', '2', lotNo: 'RQ-1', expiry: now()->addYear()->toDateString());
        $this->bom($fg, '1', [[$rm, '10']]);
        $order = $this->orders()->release($this->order($fg, '3'), $this->planner);

        $this->assertSame('30.0000', $order->materials()->valueOrFail('reserved_qty'));
        $lot = Lot::query()->where('lot_no', 'RQ-1')->firstOrFail();

        app(LotTraceService::class)->recall($lot, $this->manager);

        $balance = StockBalance::query()->where('item_id', $rm->id)->where('lot_id', $lot->id)->firstOrFail();
        $this->assertSame('0.0000', $balance->qty_reserved);
        $this->assertSame(0, Reservation::query()->where('status', ReservationStatus::Open)->count());
        $this->assertSame('0.0000', $order->materials()->valueOrFail('reserved_qty'));
        $this->assertSame(LotStatus::Blocked, $lot->refresh()->qc_status);
    }

    public function test_a_full_run_leaves_no_wip_and_every_journal_balances_and_links(): void
    {
        $fg = $this->item('FG-W', ItemClass::FinishedGood);
        $by = $this->item('BY-W', ItemClass::ByProduct);
        $a = $this->item('RM-WA');
        $b = $this->item('RM-WB');
        $this->receive($a, '100', '10');
        $this->receive($b, '100', '3');
        $center = $this->workCenter('WC-W', '100', '50');
        $bom = $this->bom($fg, '10', [[$a, '20', '5'], [$b, '10', '10', 'backflush']], [[$center, '2']]);
        $this->assertNotNull($bom);

        $order = $this->orders()->release($this->order($fg, '10'), $this->planner);
        $matA = $order->materials()->where('item_id', $a->id)->firstOrFail();
        $this->assertSame('21.0000', $matA->required_qty); // 20 × 1.05
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $matA->id, 'qty' => '30']]);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '6', 'scrap_qty' => '1', 'scrap_kind' => 'normal']);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '3', 'scrap_qty' => '1', 'scrap_kind' => 'abnormal']);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '1']);

        $m = $order->materials()->where('item_id', $a->id)->firstOrFail();
        $unused = BigDecimal::of($m->issued_qty)->minus($m->returned_qty)->minus(BigDecimal::of($m->qty_per_unit)->multipliedBy('11'))->toScale(0, RoundingMode::HalfUp);
        if ($unused->isPositive()) {
            $order = $this->orders()->returnMaterial($order, $this->planner, [['material_id' => $m->id, 'qty' => (string) $unused]]);
        }

        $order = $this->orders()->close($order, $this->planner);

        $wip = app(InventoryReportService::class)->wipAsOf(now()->toDateString());
        $this->assertTrue(($wip[$order->id] ?? BigDecimal::zero())->isZero(), 'WIP after close: '.($wip[$order->id] ?? 'none'));

        foreach (InventoryJournalEntry::query()->get() as $entry) {
            $this->assertTrue(BigDecimal::of($entry->amount)->isPositive());
            $this->assertNotSame($entry->debit_account, $entry->credit_account);
            $this->assertTrue($entry->stock_document_id !== null || $entry->production_order_id !== null, "journal {$entry->id} {$entry->memo} has no link");
        }

        $reserved = StockBalance::query()->sum('qty_reserved');
        $this->assertSame('0.0000', number_format((float) $reserved, 4, '.', ''));
    }

    public function test_bir_list_reconciles_for_a_warehouse_that_transfers_to_another(): void
    {
        $item = Item::factory()->create(['item_class' => ItemClass::RawMaterial]);
        $this->receive($item, '100', '2');
        $other = Warehouse::factory()->create();
        $dest = Location::factory()->create(['warehouse_id' => $other->id]);
        $transfer = $this->draft(DocumentType::Transfer, [[
            'item_id' => $item->id, 'qty' => '40', 'uom_id' => $item->base_uom_id,
            'from_location_id' => $this->stock->id, 'to_location_id' => $dest->id,
        ]]);
        $this->postDocument($transfer);

        $service = app(InventoryReportService::class);
        $row = $service->birList((int) now()->year, (int) $this->stock->warehouse_id)['rm'][0];

        $this->assertTrue($row['closing']->isEqualTo('60'));
        $this->assertTrue($row['opening']->plus($row['in'])->minus($row['out'])->isEqualTo($row['closing']), 'opening + in - out must equal closing');
    }

    public function test_production_documents_cannot_be_reversed_from_the_documents_screen(): void
    {
        $fg = $this->item('FG-R', ItemClass::FinishedGood);
        $rm = $this->item('RM-R');
        $this->receive($rm, '50', '2');
        $this->bom($fg, '1', [[$rm, '2']]);
        $order = $this->orders()->release($this->order($fg, '5'), $this->planner);
        $this->orders()->issue($order, $this->planner, [['material_id' => $order->materials()->valueOrFail('id'), 'qty' => '10']]);
        $issue = StockDocument::query()->where('doc_type', DocumentType::ProductionIssue)->firstOrFail();

        $this->actingAs($this->manager)->post(route('inventory.documents.reverse', $issue), ['idempotency_key' => 'rev-pi'])->assertForbidden();
        $this->assertNull($issue->fresh()?->reversed_by_id);
    }

    public function test_csv_exports_neutralise_formulas_in_names(): void
    {
        $item = Item::factory()->lotTracked()->create(['sku' => 'CSV-1', 'name' => '=HYPERLINK("http://evil")']);
        $this->receive($item, '10', '2', lotNo: '@L-1', expiry: now()->addYear()->toDateString());
        $lot = Lot::query()->where('item_id', $item->id)->firstOrFail();

        $book = $this->actingAs($this->manager)->get(route('inventory.reports.book-export'))->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $book);
        $this->assertStringNotContainsString(',=HYPERLINK', $book);

        $trace = $this->actingAs($this->manager)->get(route('inventory.lots.trace', $lot))->streamedContent();
        $this->assertStringContainsString("'=HYPERLINK", $trace);
        $this->assertStringContainsString("'@L-1", $trace);
    }

    public function test_a_backflush_shortage_rolls_the_whole_output_back_and_reservations_stay_in_sync(): void
    {
        $fg = $this->item('FG-B', ItemClass::FinishedGood);
        $a = $this->item('RM-BA');
        $b = $this->item('RM-BB');
        $this->receive($a, '100', '1');
        $this->receive($b, '5', '1');
        $this->bom($fg, '1', [[$a, '1'], [$b, '1', '0', 'backflush']]);
        $order = $this->orders()->release($this->order($fg, '10'), $this->planner);
        $this->orders()->issue($order, $this->planner, [['material_id' => $order->materials()->where('item_id', $a->id)->valueOrFail('id'), 'qty' => '10']]);
        $documents = StockDocument::query()->count();

        try {
            $this->orders()->output($order, $this->planner, ['good_qty' => '10']);
            $this->fail('Backflush should run out of stock.');
        } catch (InsufficientStockException) {
        }

        $order->refresh();
        $this->assertSame('0.0000', $order->produced_qty);
        $this->assertSame($documents, StockDocument::query()->count());
        $this->assertSame('5.0000', $this->onHand($b));
        $this->assertSame('5.0000', StockBalance::query()->where('item_id', $b->id)->valueOrFail('qty_reserved'));
        $this->assertSame('0.0000', StockBalance::query()->where('item_id', $a->id)->valueOrFail('qty_reserved'));
        $this->assertSame(0, Reservation::query()->where('item_id', $a->id)->where('status', ReservationStatus::Open)->count());

        // The deliverable stock of A excludes nothing now: 90 on hand, nothing reserved.
        $this->deliver($a, '90');
        $this->assertSame('0.0000', $this->onHand($a));
    }
}
