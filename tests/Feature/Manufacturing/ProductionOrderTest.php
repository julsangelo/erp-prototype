<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\Enums\ReservationStatus;
use App\Manufacturing\ManufacturingException;
use App\Manufacturing\WorkCenterLoad;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\ProductionOrder;
use App\Models\Reservation;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\WorkCenter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProductionOrderTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private Item $fg;

    private Item $rmA;

    private Item $rmB;

    private WorkCenter $center;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpManufacturing();

        // 10 FG per batch: 20 A (manual) + 10 B (backflush), 2 h at 100/h labour + 50/h overhead.
        // Planned unit cost = (20 × 10 + 10 × 5 + 200 + 100) / 10 = 55.
        $this->fg = $this->item('FG-1', ItemClass::FinishedGood);
        $this->rmA = $this->item('RM-A');
        $this->rmB = $this->item('RM-B');
        $this->receive($this->rmA, '100', '10');
        $this->receive($this->rmB, '100', '5');
        $this->center = $this->workCenter('WC-1', '100', '50');
        $this->bom($this->fg, '10', [[$this->rmA, '20'], [$this->rmB, '10', '0', 'backflush']], [[$this->center, '2']]);
    }

    private function released(string $qty = '10'): ProductionOrder
    {
        return $this->orders()->release($this->order($this->fg, $qty), $this->planner);
    }

    private function material(ProductionOrder $order, Item $item): int
    {
        return $order->materials()->where('item_id', $item->id)->valueOrFail('id');
    }

    private function reserved(Item $item): string
    {
        return StockBalance::query()->where('item_id', $item->id)->where('location_id', $this->stock->id)->valueOrFail('qty_reserved');
    }

    public function test_release_snapshots_the_active_bom_so_later_bom_changes_do_not_change_the_order(): void
    {
        $order = $this->released();

        $this->assertSame(ProductionOrderStatus::Released, $order->status);
        $this->assertSame(1, $order->bom_snapshot['version'] ?? null);
        $this->assertSame('55.000000', $order->bom_snapshot['planned_unit_cost'] ?? null);
        $this->assertSame('20.0000', $order->materials()->where('item_id', $this->rmA->id)->valueOrFail('required_qty'));
        $this->assertSame('2.0000', $order->operations()->valueOrFail('planned_hours'));

        // v2 doubles A; the released order keeps v1.
        $v2 = app(BomService::class)->newVersion(BomService::activeFor($this->fg->id) ?? $this->fail(), $this->planner);
        app(BomService::class)->update($v2, $this->planner, [
            'output_qty' => '10',
            'output_uom_id' => $this->fg->base_uom_id,
            'lines' => [['component_item_id' => $this->rmA->id, 'qty' => '40', 'uom_id' => $this->rmA->base_uom_id]],
        ]);
        app(BomService::class)->activate($v2, $this->planner);

        $order->refresh();
        $this->assertSame(1, $order->bom_snapshot['version'] ?? null);
        $this->assertSame('20.0000', $order->materials()->where('item_id', $this->rmA->id)->valueOrFail('required_qty'));
        $this->assertSame(2, $order->materials()->count());
    }

    public function test_release_reserves_stock_and_cancel_releases_it(): void
    {
        $order = $this->released();

        $this->assertSame('20.0000', $this->reserved($this->rmA));
        $this->assertSame('10.0000', $this->reserved($this->rmB));
        $this->assertSame('20.0000', $order->materials()->where('item_id', $this->rmA->id)->valueOrFail('reserved_qty'));
        $this->assertSame(2, Reservation::query()->where('status', ReservationStatus::Open)->count());

        $this->orders()->cancel($order, $this->planner);

        $this->assertSame('0.0000', $this->reserved($this->rmA));
        $this->assertSame('0.0000', $this->reserved($this->rmB));
        $this->assertSame(0, Reservation::query()->where('status', ReservationStatus::Open)->count());
        $this->assertSame(ProductionOrderStatus::Cancelled, $order->refresh()->status);
    }

    public function test_release_reserves_only_what_is_available(): void
    {
        $order = $this->released('60'); // needs 120 A, only 100 on hand

        $this->assertSame('100.0000', $order->materials()->where('item_id', $this->rmA->id)->valueOrFail('reserved_qty'));
        $this->assertSame('100.0000', $this->reserved($this->rmA));
    }

    public function test_reserved_stock_is_not_available_to_deliveries(): void
    {
        $this->released();

        $this->deliver($this->rmA, '80'); // 100 on hand − 20 reserved
        $this->assertSame('20.0000', $this->onHand($this->rmA));

        $this->expectException(InsufficientStockException::class);
        $this->deliver($this->rmA, '1');
    }

    public function test_issue_output_with_backflush_return_and_close_post_moves_and_costs(): void
    {
        $order = $this->released();
        $wip = Location::system(LocationType::Production);

        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '22']]);
        $this->assertSame(ProductionOrderStatus::InProgress, $order->status);
        $this->assertSame('78.0000', $this->onHand($this->rmA));
        $this->assertSame('0.0000', $this->reserved($this->rmA)); // own reservation consumed first
        $issue = StockDocument::query()->where('doc_type', DocumentType::ProductionIssue)->firstOrFail();
        $this->assertSame($wip->id, StockMove::query()->where('document_id', $issue->id)->valueOrFail('to_location_id'));
        $this->assertSame(['1160', '1150', '220.0000'], $this->moveJournal($issue));

        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '10']);
        $this->assertSame(ProductionOrderStatus::Completed, $order->status);
        $this->assertSame('90.0000', $this->onHand($this->rmB)); // backflushed 10 × 1
        $this->assertSame('0.0000', $this->reserved($this->rmB));
        $this->assertSame('10.0000', $this->onHand($this->fg));
        $output = StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->firstOrFail();
        $this->assertSame('55.000000', StockMove::query()->where('document_id', $output->id)->valueOrFail('unit_cost'));
        $this->assertSame(['1150', '1160', '550.0000'], $this->moveJournal($output));
        $this->assertSame('550.0000', $order->output_value);

        $order = $this->orders()->returnMaterial($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '2']]);
        $this->assertSame('80.0000', $this->onHand($this->rmA));
        $this->assertSame('2.0000', $order->materials()->where('item_id', $this->rmA->id)->valueOrFail('returned_qty'));
        $return = StockDocument::query()->where('doc_type', DocumentType::ProductionReturn)->firstOrFail();
        $this->assertSame(['1150', '1160', '20.0000'], $this->moveJournal($return));

        $order = $this->orders()->close($order, $this->planner);

        // Unbooked operation: planned 2 h × 10/10 applied → labour 200, overhead 100; actual 220 − 20 + 50 + 300 = 550 → no variance.
        $this->assertSame(ProductionOrderStatus::Closed, $order->status);
        $this->assertSame('250.0000', $order->material_cost);
        $this->assertSame('200.0000', $order->labour_cost);
        $this->assertSame('100.0000', $order->overhead_cost);
        $this->assertSame('0.0000', $order->variance);
        $this->assertSame([['1160', '5300', '200.0000'], ['1160', '5310', '100.0000']], $this->orderJournals($order));
    }

    public function test_close_posts_the_variance_journal(): void
    {
        $order = $this->released();
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '20']]);
        $order = $this->orders()->bookHours($order, $this->planner, [['id' => $order->operations()->valueOrFail('id'), 'actual_hours' => '3']]);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '10']);

        $order = $this->orders()->close($order, $this->planner);

        // actual = 200 + 50 + 300 + 150 = 700; output 550 → variance 150 (Dr 5185 / Cr WIP).
        $this->assertSame('150.0000', $order->variance);
        $this->assertContains(['5185', '1160', '150.0000'], $this->orderJournals($order));
    }

    public function test_booked_hours_post_applied_labour_and_overhead_journals_and_corrections(): void
    {
        $order = $this->released();
        $operation = $order->operations()->valueOrFail('id');

        $order = $this->orders()->bookHours($order, $this->planner, [['id' => $operation, 'actual_hours' => '1.5']]);
        $this->assertSame([['1160', '5300', '150.0000'], ['1160', '5310', '75.0000']], $this->orderJournals($order));
        $this->assertSame('150.0000', $order->labour_cost);

        $order = $this->orders()->bookHours($order, $this->planner, [['id' => $operation, 'actual_hours' => '1']]);
        $this->assertSame(['5300', '1160', '50.0000'], $this->orderJournals($order)[2]);
        $this->assertSame(['5310', '1160', '25.0000'], $this->orderJournals($order)[3]);
        $this->assertSame('100.0000', $order->labour_cost);
        $this->assertSame('50.0000', $order->overhead_cost);
    }

    public function test_abnormal_scrap_is_expensed_and_normal_scrap_stays_in_wip(): void
    {
        $order = $this->released();
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '20']]);

        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '6', 'scrap_qty' => '1', 'scrap_kind' => 'normal']);
        $this->assertSame([], $this->orderJournals($order));
        $this->assertSame('1.0000', $order->scrapped_qty);

        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '2', 'scrap_qty' => '1', 'scrap_kind' => 'abnormal']);
        $this->assertSame([['5191', '1160', '55.0000']], $this->orderJournals($order));
        $this->assertSame('55.0000', $order->abnormal_scrap_value);
        $this->assertSame('90.0000', $this->onHand($this->rmB)); // backflush for good + scrap = 10 units
        $this->assertSame(ProductionOrderStatus::InProgress, $order->status);
    }

    public function test_close_is_refused_while_material_is_not_returned(): void
    {
        $order = $this->released();
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '25']]);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '10']);

        try {
            $this->orders()->close($order, $this->planner);
            $this->fail('Close should be refused.');
        } catch (ManufacturingException $exception) {
            $this->assertStringContainsString('Return unused material before closing (RM-A 5', $exception->getMessage());
        }

        $this->assertSame(ProductionOrderStatus::Completed, $order->refresh()->status);
        $this->orders()->returnMaterial($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '5']]);
        $this->assertSame(ProductionOrderStatus::Closed, $this->orders()->close($order, $this->planner)->status);
    }

    public function test_close_and_output_rules_over_http(): void
    {
        $order = $this->released();
        $operator = $this->userWith(['manufacturing.view', 'manufacturing.orders.manage']);

        $this->actingAs($operator)->post(route('manufacturing.orders.issue', $order), ['lines' => [['material_id' => $this->material($order, $this->rmA), 'qty' => '20']]])
            ->assertRedirect(route('manufacturing.orders.show', $order))->assertSessionHasNoErrors();
        $this->actingAs($operator)->post(route('manufacturing.orders.output', $order), ['good_qty' => '10'])->assertSessionHasNoErrors();
        $this->actingAs($operator)->post(route('manufacturing.orders.close', $order))->assertForbidden();
        $this->actingAs($this->planner)->post(route('manufacturing.orders.close', $order))->assertSessionHasNoErrors();
        $this->actingAs($operator)->post(route('manufacturing.orders.output', $order), ['good_qty' => '1'])->assertSessionHasErrors('order');
    }

    public function test_sub_assemblies_get_child_orders_and_phantoms_are_exploded(): void
    {
        $sf = $this->item('SF-1', ItemClass::SemiFinished);
        $kit = $this->item('KIT-1', ItemClass::SemiFinished);
        $rmC = $this->item('RM-C');
        $rmD = $this->item('RM-D');
        $this->bom($sf, '1', [[$rmC, '2']]);
        $this->bom($kit, '1', [[$rmD, '3']]);
        $top = $this->item('FG-2', ItemClass::FinishedGood);
        $this->bom($top, '1', [[$sf, '1'], [$kit, '2', '0', 'manual', true]]);

        $order = $this->orders()->release($this->order($top, '5'), $this->planner);

        $materials = $order->materials()->get()->keyBy('item_id');
        $this->assertTrue($materials->has($sf->id));
        $this->assertFalse($materials->has($kit->id));
        $this->assertSame('30.0000', $materials[$rmD->id]->required_qty); // 5 × 2 × 3
        $child = ProductionOrder::query()->where('parent_id', $order->id)->firstOrFail();
        $this->assertSame($order->number.'-1', $child->number);
        $this->assertSame($sf->id, $child->item_id);
        $this->assertSame('5.0000', $child->planned_qty);
        $this->assertSame(ProductionOrderStatus::Released, $child->status);
        $this->assertSame($child->id, $materials[$sf->id]->child_order_id);
        $this->assertSame('10.0000', $child->materials()->valueOrFail('required_qty'));

        $this->orders()->cancel($order, $this->planner);
        $this->assertSame(ProductionOrderStatus::Cancelled, $child->refresh()->status);
    }

    public function test_lot_tracked_output_gets_an_auto_lot_on_quality_hold(): void
    {
        $this->features(on: [Feature::Lots, Feature::QualityHold, Feature::Expiry]);
        $fg = Item::factory()->lotTracked(true)->create(['sku' => 'FG-LOT', 'item_class' => ItemClass::FinishedGood, 'qc_required' => true, 'shelf_life_days' => 365]);
        $this->bom($fg, '1', [[$this->rmA, '1']]);
        $order = $this->orders()->release($this->order($fg, '4'), $this->planner);
        $this->orders()->issue($order, $this->planner, [['material_id' => $this->material($order, $this->rmA), 'qty' => '4']]);

        $this->orders()->output($order, $this->planner, ['good_qty' => '4']);

        $lot = Lot::query()->where('item_id', $fg->id)->firstOrFail();
        $this->assertSame($order->number.'-01', $lot->lot_no);
        $this->assertSame(LotStatus::Quarantine, $lot->qc_status);
        $this->assertSame(CarbonImmutable::today()->addDays(365)->toDateString(), $lot->expiry_date?->toDateString());
    }

    public function test_work_center_load_counts_planned_hours_of_the_week_against_effective_capacity(): void
    {
        $center = $this->workCenter('WC-L', '10', '5', '8', '50'); // 4 effective hours per day, 24 per week
        $item = $this->item('FG-L', ItemClass::FinishedGood);
        $this->bom($item, '1', [[$this->rmA, '1']], [[$center, '2']]);
        $tuesday = CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY)->addDay();
        $this->orders()->release($this->order($item, '3', $tuesday->toDateString()), $this->planner); // 6 h on Tuesday
        $this->order($item, '1', $tuesday->addWeek()->toDateString()); // next week, draft: not counted

        $load = app(WorkCenterLoad::class)->forWeek([$center->id])[$center->id];

        $this->assertSame('6.0000', (string) $load['days'][1]['hours']->toScale(4));
        $this->assertSame('0', (string) $load['days'][0]['hours']);
        $this->assertSame(25, $load['pct']);
        $this->assertSame('4.0000', (string) $load['capacity']);
    }

    /** @return array{string, string, string} */
    private function moveJournal(StockDocument $document): array
    {
        $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->whereNotNull('stock_move_id')->orderBy('id')->firstOrFail();

        return [$entry->debit_account, $entry->credit_account, $entry->amount];
    }
}
