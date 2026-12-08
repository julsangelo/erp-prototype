<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\DocumentService;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\CountType;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\FeatureLocks;
use App\Inventory\InventoryReportService;
use App\Inventory\Planning\MaterialPlanningService;
use App\Inventory\ReplenishmentService;
use App\Inventory\StockCountService;
use App\Inventory\StockFigures;
use App\Inventory\SubcontractorLocations;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\Enums\ProductionOrderType;
use App\Manufacturing\Enums\VarianceCause;
use App\Manufacturing\ManufacturingException;
use App\Manufacturing\ReservationService;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\MrpBucket;
use App\Models\MrpRun;
use App\Models\PostingRequest;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderVariance;
use App\Models\ProductionOutput;
use App\Models\ReasonCode;
use App\Models\ReorderRule;
use App\Models\Reservation;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\ItemFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class SubcontractTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private Location $sub;

    private Item $fg;

    private Item $rm1;

    private Item $rm2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
        $this->sub = app(SubcontractorLocations::class)->forSupplier(501, 'acme', 'Acme Sewing');
        $this->fg = $this->item('FG-1', ItemClass::FinishedGood);
        $this->rm1 = $this->item('RM-1');
        $this->rm2 = $this->item('RM-2', ItemClass::RawMaterial, 'kg');
        // Per FG unit: 2 pcs RM-1 + 1 kg RM-2 with 10 % scrap → 1.1 kg.
        $this->bom($this->fg, '1', [[$this->rm1, '2'], [$this->rm2, '1', '10']]);
        $this->receive($this->rm1, '100', '10');
        $this->receive($this->rm2, '50', '4');
    }

    // ------------------------------------------------------------------ subcontractor location

    public function test_for_supplier_is_idempotent_and_sits_under_the_first_warehouse_without_creating_one(): void
    {
        $warehouses = Warehouse::query()->count();

        $again = app(SubcontractorLocations::class)->forSupplier(501, 'other', 'Renamed');
        $second = app(SubcontractorLocations::class)->forSupplier(502, 'ACME', 'Acme two');

        $this->assertSame($this->sub->id, $again->id);
        $this->assertSame('SUB-ACME', $this->sub->code);
        $this->assertSame(LocationType::Subcontractor, $this->sub->type);
        $this->assertSame(501, $this->sub->supplier_id);
        $this->assertSame($this->stock->warehouse_id, $this->sub->warehouse_id);
        $this->assertSame('SUB-ACME-2', $second->code);
        $this->assertSame($warehouses, Warehouse::query()->count());
        $this->assertSame(1, Location::query()->where('supplier_id', 501)->count());
        $this->assertNotContains(Feature::MultiWarehouse, app(FeatureLocks::class)->locked());
    }

    public function test_clerks_cannot_pick_the_subcontractor_location_on_inventory_documents(): void
    {
        $line = ['item_id' => $this->rm1->id, 'qty' => '1', 'uom_id' => $this->rm1->base_uom_id];
        $attempts = [
            [DocumentType::Transfer, [[...$line, 'from_location_id' => $this->stock->id, 'to_location_id' => $this->sub->id]], []],
            [DocumentType::Transfer, [[...$line, 'from_location_id' => $this->sub->id, 'to_location_id' => $this->stock->id]], []],
            [DocumentType::Receipt, [[...$line, 'to_location_id' => $this->sub->id, 'unit_cost' => '1']], []],
            [DocumentType::Delivery, [[...$line, 'from_location_id' => $this->sub->id]], []],
            [DocumentType::Adjustment, [[...$line, 'direction' => 'gain', 'to_location_id' => $this->sub->id, 'unit_cost' => '1']], []],
            [DocumentType::Scrap, [[...$line, 'from_location_id' => $this->sub->id]], []],
        ];

        foreach ($attempts as [$type, $lines, $header]) {
            try {
                $this->draft($type, $lines, $header);
                $this->fail("{$type->value} accepted the subcontractor location.");
            } catch (StockRuleException $exception) {
                $this->assertSame('Choose an active warehouse location.', $exception->getMessage());
            }
        }

        // An order that is not subcontract (or another location) cannot unlock it either.
        $inHouse = $this->order($this->fg, '1');
        $this->expectException(StockRuleException::class);
        app(DocumentService::class)->createDraft($this->clerk, DocumentType::Transfer, [
            'posting_date' => now()->toDateString(),
            'lines' => [[...$line, 'from_location_id' => $this->stock->id, 'to_location_id' => $this->sub->id]],
        ], $inHouse);
    }

    public function test_the_document_screen_never_offers_the_subcontractor_location(): void
    {
        $this->actingAs($this->manager)->get(route('inventory.documents.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('options.locations', fn ($locations): bool => collect($locations)->doesntContain('id', $this->sub->id)));
    }

    public function test_stock_at_the_subcontractor_is_valued_and_counted_but_never_available(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20']]);

        // Warehouse-level figures: on hand includes the 20 pcs at the subcontractor, available does not.
        $figures = app(StockFigures::class)->forItems([$this->rm1->id])[$this->rm1->id];
        $this->assertSame('100', (string) $figures['on_hand']->strippedOfTrailingZeros());
        $this->assertSame('80', (string) $figures['available']->strippedOfTrailingZeros());
        $this->actingAs($this->manager)->get(route('inventory.stock.index', ['view' => 'item', 'warehouse' => $this->stock->warehouse_id, 'search' => 'RM-1']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.sku', 'RM-1')
                ->where('rows.data.0.on_hand', '100')
                ->where('rows.data.0.available', '80'));
        $this->actingAs($this->manager)->get(route('inventory.stock.index', ['view' => 'location', 'search' => 'SUB-ACME']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rows.data.0.location', 'SUB-ACME (at subcontractor)')
                ->where('rows.data.0.status', 'at_subcontractor')
                ->where('rows.data.0.available', '0'));
        $this->actingAs($this->manager)->get(route('inventory.stock.index', ['status' => 'available', 'search' => 'SUB-ACME']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('rows.data', []));

        // No reservations at the subcontractor.
        $this->assertSame('0', (string) app(ReservationService::class)->reserve($order, $this->rm1->id, $this->sub, BigDecimal::of('5'))->strippedOfTrailingZeros());

        // Replenishment on hand (internal locations only).
        ReorderRule::query()->create(['company_id' => Company::current()->id, 'item_id' => $this->rm1->id, 'warehouse_id' => $this->stock->warehouse_id, 'min_qty' => '90', 'max_qty' => '200', 'multiple' => '1']);
        $suggestion = collect(app(ReplenishmentService::class)->suggestions())->firstWhere('rule.item_id', $this->rm1->id);
        $this->assertNotNull($suggestion);
        $this->assertSame('80', (string) $suggestion['on_hand']->strippedOfTrailingZeros());

        // Valuation and BIR include it; the BIR row says how much is at the subcontractor.
        $reports = app(InventoryReportService::class);
        $this->assertSame('100', (string) $reports->stockAsOf(now()->toDateString(), $this->stock->warehouse_id)[$this->rm1->id]['qty']->strippedOfTrailingZeros());
        $this->assertSame('1200', (string) $reports->valuation(now()->toDateString(), null, 'class')['total']->strippedOfTrailingZeros());
        $row = collect($reports->birList((int) now()->year)['rm'])->first(fn (array $row): bool => $row['item']->id === $this->rm1->id);
        $this->assertSame('100', (string) $row['closing']->strippedOfTrailingZeros());
        $this->assertSame('incl. 20 at subcontractor', $row['note']);

        // A stock count can scope the subcontractor location.
        $counts = app(StockCountService::class);
        $count = $counts->create($this->manager, ['name' => 'At Acme', 'count_type' => CountType::cases()[0]->value, 'warehouse_id' => $this->stock->warehouse_id, 'location_id' => $this->sub->id]);
        $count = $counts->start($count, $this->manager);
        $this->assertSame([[$this->rm1->id, $this->sub->id, '20.0000']], $count->lines()->get()->map(fn ($line): array => [$line->item_id, $line->location_id, $line->expected_qty])->all());
    }

    // ------------------------------------------------------------------ create / update / cancel

    public function test_create_subcontract_is_released_with_materials_reservations_and_the_fee_in_the_planned_cost(): void
    {
        $order = $this->subcontract('10', '15', poLine: 4401);

        $this->assertSame(ProductionOrderType::Subcontract, $order->order_type);
        $this->assertSame(ProductionOrderStatus::Released, $order->status);
        $this->assertSame(4401, $order->purchase_order_line_id);
        $this->assertSame($this->sub->id, $order->consume_location_id);
        $this->assertStringStartsWith('MO-', $order->number);
        // 2 × 10 + 1.1 × 4 = 24.4 materials per unit + 15 fee.
        $this->assertSame('24.400000', $order->bom_snapshot['materials_unit_cost']);
        $this->assertSame('15.000000', $order->bom_snapshot['external_unit_cost']);
        $this->assertSame('39.400000', $order->bom_snapshot['planned_unit_cost']);
        $this->assertSame([], $order->bom_snapshot['operations']);
        $this->assertSame([[$this->rm1->id, '20.0000', '20.0000'], [$this->rm2->id, '11.0000', '11.0000']], $this->materials($order));
        $this->assertSame('20.0000', StockBalance::query()->where('item_id', $this->rm1->id)->where('location_id', $this->stock->id)->value('qty_reserved'));
        $this->assertSame(0, $order->operations()->count());
    }

    public function test_sub_assemblies_get_no_child_orders(): void
    {
        $sa = $this->item('SA-1', ItemClass::SemiFinished);
        $kit = $this->item('KIT-1', ItemClass::FinishedGood);
        $this->bom($sa, '1', [[$this->rm1, '1']]);
        $this->bom($kit, '1', [[$sa, '2']]);

        $order = $this->orders()->createSubcontract($this->planner, $this->data($kit, '3'));

        $this->assertSame(0, $order->children()->count());
        $this->assertSame([[$sa->id, '6.0000', '0.0000']], $this->materials($order));
        $this->assertNull($order->materials()->sole()->child_order_id);
    }

    public function test_create_validates_the_bom_and_the_consume_location(): void
    {
        foreach ([['consume_location_id' => $this->stock->id], ['bom_id' => 999999], ['planned_qty' => '0'], ['external_unit_cost' => '-1']] as $override) {
            try {
                $this->orders()->createSubcontract($this->planner, [...$this->data($this->fg, '5'), ...$override]);
                $this->fail('Invalid subcontract data was accepted: '.json_encode($override));
            } catch (ManufacturingException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(0, ProductionOrder::query()->count());
    }

    public function test_update_qty_recomputes_requirements_reservations_and_cost_and_is_refused_below_received(): void
    {
        $order = $this->subcontract('10');

        $order = $this->orders()->updateSubcontractQty($order, $this->planner, '5', '20');

        $this->assertSame('5.0000', $order->planned_qty);
        $this->assertSame('44.400000', $order->bom_snapshot['planned_unit_cost']);
        $this->assertSame([[$this->rm1->id, '10.0000', '10.0000'], [$this->rm2->id, '5.5000', '5.5000']], $this->materials($order));
        $this->assertSame('10.0000', StockBalance::query()->where('item_id', $this->rm1->id)->where('location_id', $this->stock->id)->value('qty_reserved'));

        $this->send($order, [[$this->rm1, '10'], [$this->rm2, '5.5']]);
        $this->receiveFg($order, '3', '1');

        try {
            $this->orders()->updateSubcontractQty($order, $this->planner, '2.5', '20');
            $this->fail('The quantity went below what was received.');
        } catch (ManufacturingException $exception) {
            $this->assertSame('planned_qty', $exception->field());
        }

        $order = $this->orders()->updateSubcontractQty($order, $this->planner, '4', '20');
        $this->assertSame('4.0000', $order->planned_qty);
    }

    public function test_cancel_is_allowed_before_anything_was_sent_and_refused_after(): void
    {
        $open = $this->subcontract('10');
        $cancelled = $this->orders()->cancel($open, $this->planner);
        $this->assertSame(ProductionOrderStatus::Cancelled, $cancelled->status);
        $this->assertSame(0, Reservation::query()->where('source_id', $open->id)->where('status', 'open')->count());

        $sent = $this->subcontract('10');
        $this->send($sent, [[$this->rm1, '2']]);
        $this->send($sent, [[$this->rm1, '1']], 'return');

        $this->expectException(ManufacturingException::class);
        $this->orders()->cancel($sent->refresh(), $this->planner);
    }

    public function test_cancel_works_after_everything_sent_was_returned(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']], 'return');
        $journals = InventoryJournalEntry::query()->count();

        $cancelled = $this->orders()->cancel($order->refresh(), $this->planner);

        $this->assertSame(ProductionOrderStatus::Cancelled, $cancelled->status);
        $this->assertSame(0, Reservation::query()->where('source_id', $order->id)->where('status', 'open')->count());
        $this->assertSame($journals, InventoryJournalEntry::query()->count());
        $this->assertSame(0, InventoryJournalEntry::query()->where('production_order_id', $order->id)->count());
    }

    public function test_cancel_moves_external_cost_out_of_wip_to_production_variance(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20']]);
        $this->orders()->addExternalCost($order, '50', '2110', 'supplier_invoice', 1, CarbonImmutable::today(), $this->planner, 'ext-c');
        $this->send($order, [[$this->rm1, '20']], 'return');

        $cancelled = $this->orders()->cancel($order->refresh(), $this->planner);

        $this->assertSame(ProductionOrderStatus::Cancelled, $cancelled->status);
        $this->assertSame('50.0000', $cancelled->variance);
        $entry = InventoryJournalEntry::query()->where('production_order_id', $order->id)->where('debit_account', '5185')->sole();
        $this->assertSame(['5185', '1160', '50.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $entries = InventoryJournalEntry::query()->where('production_order_id', $order->id)->get();
        $wip = $entries->where('debit_account', '1160')->sum(fn ($e) => (float) $e->amount) - $entries->where('credit_account', '1160')->sum(fn ($e) => (float) $e->amount);
        $this->assertEquals(0, $wip);
        $row = ProductionOrderVariance::query()->where('production_order_id', $order->id)->sole();
        $this->assertSame([VarianceCause::SubcontractFee, '5185', '50.0000', 'Cancelled with no output'], [$row->cause, $row->account, $row->amount, $row->detail]);
    }

    public function test_cancel_is_refused_while_components_remain_at_the_subcontractor(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20']]);
        $this->send($order, [[$this->rm1, '5']], 'return');

        try {
            $this->orders()->cancel($order->refresh(), $this->planner);
            $this->fail('Cancelled with components at the subcontractor.');
        } catch (ManufacturingException $exception) {
            $this->assertStringContainsString('RM-1', $exception->getMessage());
            $this->assertStringContainsString('15', $exception->getMessage());
        }

        $this->assertSame(ProductionOrderStatus::InProgress, $order->refresh()->status);
    }

    public function test_cancel_is_refused_after_a_good_or_scrap_receipt(): void
    {
        foreach ([['5', '0'], ['0', '2']] as [$good, $scrap]) {
            $order = $this->subcontract('10');
            $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
            $this->receiveFg($order, $good, $scrap);
            $this->send($order, [[$this->rm1, '10']], 'return');

            try {
                $this->orders()->cancel($order->refresh(), $this->planner);
                $this->fail('Cancelled after a receipt.');
            } catch (ManufacturingException $exception) {
                $this->assertStringContainsString('already received output; close it instead', $exception->getMessage());
            }
        }
    }

    public function test_an_in_progress_in_house_order_still_cannot_be_cancelled(): void
    {
        $order = $this->order($this->fg, '1');
        $order->status = ProductionOrderStatus::InProgress;
        $order->save();

        $this->expectException(ManufacturingException::class);
        $this->orders()->cancel($order, $this->planner);
    }

    // ------------------------------------------------------------------ send / return / write off

    public function test_send_and_return_post_transfers_linked_to_the_order_consuming_reservations_without_journals(): void
    {
        $order = $this->subcontract('10');

        $sent = $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']], key: 'send-1');

        $this->assertSame(DocumentType::Transfer, $sent->doc_type);
        $this->assertSame(DocumentStatus::Posted, $sent->status);
        $this->assertSame($order->id, $sent->source_id);
        $this->assertSame([$this->stock->id, $this->sub->id], [$sent->from_location_id, $sent->to_location_id]);
        $this->assertSame('80.0000', $this->onHand($this->rm1));
        $this->assertSame('20.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame('200.0000', StockBalance::query()->where('item_id', $this->rm1->id)->where('location_id', $this->sub->id)->value('value'));
        $this->assertSame(0, InventoryJournalEntry::query()->where('stock_document_id', $sent->id)->count());
        $this->assertSame([[$this->rm1->id, '20.0000', '0.0000'], [$this->rm2->id, '11.0000', '0.0000']], $this->materials($order));
        $this->assertSame('0.0000', StockBalance::query()->where('item_id', $this->rm1->id)->where('location_id', $this->stock->id)->value('qty_reserved'));
        $this->assertSame(ProductionOrderStatus::InProgress, $order->refresh()->status);

        // Same key again: the same document, nothing new.
        $this->assertSame($sent->id, $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']], key: 'send-1')->id);
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::Transfer)->count());

        $returned = $this->send($order, [[$this->rm1, '5']], 'return');
        $this->assertSame([$this->sub->id, $this->stock->id], [$returned->from_location_id, $returned->to_location_id]);
        $this->assertSame('15.0000', $this->onHand($this->rm1, $this->sub));
        // Back at the source and still needed: reserved again.
        $this->assertSame('5.0000', StockBalance::query()->where('item_id', $this->rm1->id)->where('location_id', $this->stock->id)->value('qty_reserved'));

        $this->expectException(ManufacturingException::class);
        $this->send($order, [[$this->rm1, '16']], 'return');
    }

    public function test_write_off_posts_a_scrap_document_at_the_consume_location_bypassing_approval(): void
    {
        $this->features(on: [Feature::AdjustmentApproval]);
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20']]);

        $document = $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, '3')], $reason->id, CarbonImmutable::today(), 'wo-1');

        $this->assertSame(DocumentType::Scrap, $document->doc_type);
        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame($reason->id, $document->reason_code_id);
        $this->assertSame($order->id, $document->source_id);
        $this->assertSame('17.0000', $this->onHand($this->rm1, $this->sub));
        $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->sole();
        $this->assertSame(['5191', '1150', '30.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $this->assertSame([$this->rm1->id => '17.0000'], $this->orders()->componentsAtSubcontractor($order));

        $this->expectException(ManufacturingException::class);
        $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, '18')], $reason->id, CarbonImmutable::today(), 'wo-2');
    }

    public function test_components_at_subcontractor_follow_sends_returns_write_offs_and_receipts(): void
    {
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $order = $this->subcontract('10');

        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->send($order, [[$this->rm1, '2']], 'return');
        $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm2, '1')], $reason->id, CarbonImmutable::today(), 'wo-x');
        $this->receiveFg($order, '5');

        // RM-1: 20 − 2 − 2×5 = 8; RM-2: 11 − 1 − 1.1×5 = 4.5.
        $this->assertSame([$this->rm1->id => '8.0000', $this->rm2->id => '4.5000'], $this->orders()->componentsAtSubcontractor($order));
        $this->assertSame('8.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame('4.5000', $this->onHand($this->rm2, $this->sub));
    }

    // ------------------------------------------------------------------ receive

    public function test_receive_posts_the_issue_the_fee_and_the_output_in_one_go(): void
    {
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);

        $output = $this->receiveFg($order, '5', fee: '75');

        $this->assertSame(DocumentType::ProductionOutput, $output->doc_type);
        $issue = StockDocument::query()->where('source_id', $order->id)->where('doc_type', DocumentType::ProductionIssue)->sole();
        $this->assertSame($this->sub->id, $issue->from_location_id);
        // Issue at the moving average: 10 × 10 + 5.5 × 4 = 122.
        $this->assertSame([['1160', '1150', '100.0000'], ['1160', '1150', '22.0000']], $this->documentJournals($issue));
        $fee = InventoryJournalEntry::query()->where('production_order_id', $order->id)->whereNull('stock_document_id')->sole();
        $this->assertSame(['1160', '2110', '75.0000'], [$fee->debit_account, $fee->credit_account, $fee->amount]);
        // Output at the planned unit cost 39.4 (fee included): 197.
        $this->assertSame([['1150', '1160', '197.0000']], $this->documentJournals($output));
        $this->assertSame('5.0000', $this->onHand($this->fg));

        $order->refresh();
        $this->assertSame(['5.0000', '0.0000', '75.0000', '197.0000', '122.0000'], [$order->produced_qty, $order->scrapped_qty, $order->external_cost, $order->output_value, $order->material_cost]);
        $this->assertSame(ProductionOrderStatus::InProgress, $order->status);
        $row = ProductionOutput::query()->where('production_order_id', $order->id)->sole();
        $this->assertSame([$output->id, $issue->id], [$row->document_id, $row->backflush_document_id]);

        $this->receiveFg($order, '5', fee: '75');
        $this->assertSame(ProductionOrderStatus::Completed, $order->refresh()->status);
    }

    public function test_receive_follows_the_lot_and_quarantine_rules_of_production_output(): void
    {
        $this->features(on: [Feature::Lots, Feature::QualityHold]);
        $fg = Item::factory()->lotTracked()->create(['sku' => 'FG-LOT', 'item_class' => ItemClass::FinishedGood, 'qc_required' => true, 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->bom($fg, '1', [[$this->rm1, '1']]);
        $order = $this->orders()->createSubcontract($this->planner, $this->data($fg, '4'));
        $this->send($order, [[$this->rm1, '4']]);

        $auto = $this->receiveFg($order, '2');
        $given = $this->receiveFg($order, '2', lotNo: 'ACME-77');

        $this->assertSame($order->number.'-01', $auto->lines()->sole()->lot_no);
        $this->assertSame('ACME-77', $given->lines()->sole()->lot_no);
        $this->assertSame('quarantine', $auto->lines()->sole()->lot?->qc_status->value);
    }

    public function test_the_materials_override_replaces_the_bom_quantities(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);

        $this->receiveFg($order, '5', materials: [['item_id' => $this->rm1->id, 'qty' => '12']]);

        $this->assertSame([$this->rm1->id => '8.0000', $this->rm2->id => '11.0000'], $this->orders()->componentsAtSubcontractor($order));
        $this->assertSame([[$this->rm1->id, '12.0000'], [$this->rm2->id, '0.0000']], $order->materials()->orderBy('item_id')->get()->map(fn ($material): array => [$material->item_id, $material->issued_qty])->all());
    }

    public function test_a_shortage_at_the_subcontractor_is_refused_and_nothing_is_posted(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '4'], [$this->rm2, '11']]);
        $documents = StockDocument::query()->count();
        $journals = InventoryJournalEntry::query()->count();

        try {
            $this->receiveFg($order, '5', fee: '75', key: 'short');
            $this->fail('A receipt beyond the components at the subcontractor was posted.');
        } catch (ManufacturingException $exception) {
            $this->assertSame('materials', $exception->field());
            $this->assertStringContainsString('Only 4 pcs of RM-1 is at the subcontractor', $exception->getMessage());
        }

        $this->assertSame($documents, StockDocument::query()->count());
        $this->assertSame($journals, InventoryJournalEntry::query()->count());
        $this->assertSame('0.0000', $order->refresh()->produced_qty);
        $this->assertSame('0.0000', $order->external_cost);
        $this->assertFalse(PostingRequest::query()->where('idempotency_key', 'short')->exists());
    }

    public function test_receive_is_idempotent_per_key_and_refuses_a_reused_key_with_other_data(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);

        $first = $this->receiveFg($order, '5', fee: '75', key: 'rcv-1');
        $again = $this->receiveFg($order, '5', fee: '75', key: 'rcv-1');

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, ProductionOutput::query()->where('production_order_id', $order->id)->count());
        $this->assertSame('5.0000', $order->refresh()->produced_qty);
        $this->assertSame(1, InventoryJournalEntry::query()->where('production_order_id', $order->id)->whereNull('stock_document_id')->count());

        $this->expectException(DocumentStateException::class);
        $this->receiveFg($order, '4', fee: '60', key: 'rcv-1');
    }

    public function test_receive_respects_the_frozen_date(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->toDateString();
        $settings->save();

        $this->expectException(PostingDateException::class);
        $this->receiveFg($order, '5');
    }

    public function test_receipt_documents_cannot_be_reversed_from_the_inventory_screen(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $output = $this->receiveFg($order, '5');

        $this->assertFalse($this->manager->can('reverse', $output));
    }

    // ------------------------------------------------------------------ external cost / close

    public function test_add_external_cost_goes_to_wip_while_open_and_to_production_variance_once_closed(): void
    {
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->receiveFg($order, '10', fee: '150');

        $open = $this->orders()->addExternalCost($order, '12.50', '2110', 'supplier_invoice', 9, CarbonImmutable::today(), $this->planner, 'ext-1');
        $this->assertSame(['1160', '2110', '12.5000', false], [$open->debitAccount, $open->creditAccount, $open->amount, $open->toVariance]);
        $this->assertSame('162.5000', $order->refresh()->external_cost);
        $replay = $this->orders()->addExternalCost($order, '12.50', '2110', 'supplier_invoice', 9, CarbonImmutable::today(), $this->planner, 'ext-1');
        $this->assertSame($open->journalEntryId, $replay->journalEntryId);

        $negative = $this->orders()->addExternalCost($order, '-2.50', '2110', 'supplier_invoice', 10, CarbonImmutable::today(), $this->planner, 'ext-2');
        $this->assertSame(['2110', '1160', '-2.5000'], [$negative->debitAccount, $negative->creditAccount, $negative->amount]);
        $entry = InventoryJournalEntry::query()->findOrFail($negative->journalEntryId);
        $this->assertSame(['2110', '1160', '2.5000', 'supplier_invoice', 10, $order->id], [$entry->debit_account, $entry->credit_account, $entry->amount, $entry->source_type, $entry->source_id, $entry->production_order_id]);

        $order = $this->orders()->close($order, $this->planner);
        // Actual 244 + 160 fee = 404 vs output 394: variance 10 (the fee difference).
        $this->assertSame('10.0000', $order->variance);

        $closed = $this->orders()->addExternalCost($order, '-4', '2110', 'supplier_invoice', 11, CarbonImmutable::today(), $this->planner, 'ext-3');
        $this->assertSame(['2110', '5185', true], [$closed->debitAccount, $closed->creditAccount, $closed->toVariance]);
        $this->assertSame('6.0000', $order->refresh()->variance);
        $this->assertSame('160.0000', $order->external_cost);
        $this->assertTrue(ProductionOrderVariance::query()->where('production_order_id', $order->id)->where('cause', VarianceCause::SubcontractFee)->where('amount', '-4.0000')->exists());

        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->toDateString();
        $settings->save();
        $this->expectException(PostingDateException::class);
        $this->orders()->addExternalCost($order, '1', '2110', 'supplier_invoice', 12, CarbonImmutable::today(), $this->planner, 'ext-4');
    }

    public function test_close_is_refused_while_components_remain_at_the_subcontractor(): void
    {
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '22'], [$this->rm2, '11']]);
        $this->receiveFg($order, '10', fee: '150');

        try {
            $this->orders()->close($order, $this->planner);
            $this->fail('An order with components at the subcontractor was closed.');
        } catch (ManufacturingException $exception) {
            $this->assertStringStartsWith('Return or write off components still at the subcontractor before closing', $exception->getMessage());
        }

        $this->send($order, [[$this->rm1, '1']], 'return');
        $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, '1')], $reason->id, CarbonImmutable::today(), 'wo-close');
        $closed = $this->orders()->close($order, $this->planner);

        $this->assertSame(ProductionOrderStatus::Closed, $closed->status);
        // Actual = materials 244 + fee 150 = 394 = output 10 × 39.4: no variance.
        $this->assertSame('0.0000', $closed->variance);
        $this->assertSame(0, Reservation::query()->where('source_id', $order->id)->where('status', 'open')->count());
    }

    public function test_a_standard_cost_close_splits_the_fee_difference_to_subcontract_fee(): void
    {
        $this->fg->costing_method = CostingMethod::Standard;
        $this->fg->standard_cost = '40';
        $this->fg->save();
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $output = $this->receiveFg($order, '10', fee: '170');

        $this->assertSame([['1150', '1160', '400.0000']], $this->documentJournals($output));
        $closed = $this->orders()->close($order, $this->planner);

        // Actual 244 + 170 = 414 vs 400 at standard: 14 = fee 20 over plan + materials 6 under (24.4 vs 25 in the standard).
        $this->assertSame('14.0000', $closed->variance);
        $rows = ProductionOrderVariance::query()->where('production_order_id', $order->id)->get()->mapWithKeys(fn ($row): array => [$row->cause->value => [$row->account, $row->amount]])->all();
        $this->assertSame(['5185', '20.0000'], $rows['subcontract_fee']);
        $this->assertSame(['5181', '-6.0000'], $rows['material_usage']);
    }

    // ------------------------------------------------------------------ planning / screens

    public function test_planning_counts_finished_goods_supply_and_only_unsent_component_demand(): void
    {
        $tight = $this->item('RM-T');
        $fg = $this->item('FG-T', ItemClass::FinishedGood);
        $this->bom($fg, '1', [[$tight, '2']]);
        $this->receive($tight, '15', '1');
        $order = $this->orders()->createSubcontract($this->planner, $this->data($fg, '10'));
        $this->send($order, [[$tight, '10']]);

        $run = app(MaterialPlanningService::class)->run($this->planner, 4, 'orders_only', Warehouse::query()->findOrFail($this->stock->warehouse_id));

        // Required 20: 10 at the subcontractor (neither supply nor demand), 5 reserved at the source → demand 5.
        $this->assertSame('5', $this->bucket($run, $tight, 'gross'));
        // The 10 at the subcontractor never count as on hand: the free stock is 0, so 5 must be planned.
        $this->assertSame('5', $this->bucket($run, $tight, 'planned_receipt'));
        $this->assertSame('10', $this->bucket($run, $fg, 'scheduled_receipts'));
    }

    public function test_inventory_screens_show_the_type_and_hide_actions_and_costs(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '4']]);

        $this->actingAs($this->manager)->get(route('manufacturing.orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('orders.0.order_type', 'subcontract')
                ->where('orders.0.order_type_label', 'Subcontract'));
        $this->actingAs($this->manager)->get(route('manufacturing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('order.order_type', 'subcontract')
                ->where('order.subcontract.consume_location', 'SUB-ACME (at subcontractor)')
                ->where('order.subcontract.at_subcontractor.0.qty', '4')
                ->where('can.manage', false)
                ->where('cost.planned.external', fn ($value): bool => $value !== null));

        $viewer = $this->userWith(['manufacturing.view']);
        $this->actingAs($viewer)->get(route('manufacturing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('cost', null)->where('order.variance', null));

        // The in-house actions are refused for subcontract orders (service and HTTP).
        try {
            $this->orders()->issue($order, $this->planner, [['material_id' => $order->materials()->firstOrFail()->id, 'qty' => '1']]);
            $this->fail('An in-house issue was posted on a subcontract order.');
        } catch (ManufacturingException) {
            $this->addToAssertionCount(1);
        }

        $this->actingAs($this->planner)->post(route('manufacturing.orders.cancel', $order))->assertSessionHasErrors('order');
        $this->assertSame(ProductionOrderStatus::InProgress, $order->refresh()->status);
    }

    // ------------------------------------------------------------------ helpers

    private function subcontract(string $qty, string $fee = '15', ?int $poLine = null): ProductionOrder
    {
        return $this->orders()->createSubcontract($this->planner, [...$this->data($this->fg, $qty, $fee), 'purchase_order_line_id' => $poLine]);
    }

    /** @return array{item_id: int, bom_id: int, planned_qty: string, uom_id: int, planned_date: string, source_location_id: int, consume_location_id: int, output_location_id: int, purchase_order_line_id: int|null, external_unit_cost: string} */
    private function data(Item $item, string $qty, string $fee = '15'): array
    {
        return [
            'item_id' => $item->id,
            'bom_id' => (int) BomService::activeFor($item->id)?->id,
            'planned_qty' => $qty,
            'uom_id' => $item->base_uom_id,
            'planned_date' => now()->toDateString(),
            'source_location_id' => $this->stock->id,
            'consume_location_id' => $this->sub->id,
            'output_location_id' => $this->stock->id,
            'purchase_order_line_id' => null,
            'external_unit_cost' => $fee,
        ];
    }

    /** @return array{item_id: int, qty: string, uom_id: int} */
    private function line(Item $item, string $qty): array
    {
        return ['item_id' => $item->id, 'qty' => $qty, 'uom_id' => $item->base_uom_id];
    }

    /** @param  list<array{0: Item, 1: string}>  $lines */
    private function send(ProductionOrder $order, array $lines, string $step = 'send', ?string $key = null): StockDocument
    {
        $lines = array_map(fn (array $line): array => $this->line($line[0], $line[1]), $lines);
        $key ??= (string) Str::uuid();

        return $step === 'send'
            ? $this->orders()->sendComponents($order, $this->planner, $lines, CarbonImmutable::today(), $key)
            : $this->orders()->returnComponents($order, $this->planner, $lines, CarbonImmutable::today(), $key);
    }

    /** @param  list<array{item_id: int, qty: string}>|null  $materials */
    private function receiveFg(ProductionOrder $order, string $good, string $scrap = '0', string $fee = '0', ?array $materials = null, ?string $key = null, ?string $lotNo = null): StockDocument
    {
        return $this->orders()->receiveSubcontract($order, $this->planner, array_filter([
            'good_qty' => $good,
            'scrap_qty' => $scrap,
            'fee_amount' => $fee,
            'fee_credit_account' => '2110',
            'materials' => $materials,
            'lot_no' => $lotNo,
            'date' => now()->toDateString(),
            'idempotency_key' => $key ?? (string) Str::uuid(),
        ], fn ($value): bool => $value !== null));
    }

    /** @return list<array{0: int, 1: string, 2: string}> [item, required, reserved] per material */
    private function materials(ProductionOrder $order): array
    {
        return $order->materials()->orderBy('item_id')->get()->map(fn ($material): array => [$material->item_id, $material->required_qty, $material->reserved_qty])->all();
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function documentJournals(StockDocument $document): array
    {
        return InventoryJournalEntry::query()->where('stock_document_id', $document->id)->orderBy('id')->get()
            ->map(fn (InventoryJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])->all();
    }

    private function bucket(MrpRun $run, Item $item, string $key): string
    {
        $value = (string) MrpBucket::query()->where('run_id', $run->id)->where('item_id', $item->id)->orderBy('week_start')->value($key);

        return rtrim(rtrim($value, '0'), '.');
    }
}
