<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Enums\ReplenishBy;
use App\Inventory\Format;
use App\Inventory\InventoryReportService;
use App\Inventory\LotTraceService;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Item;
use App\Models\Lot;
use App\Models\ProductionOrder;
use App\Models\ReorderRule;
use App\Models\StockDocument;
use App\Models\WorkCenter;
use Brick\Math\BigDecimal;
use Database\Factories\ItemFactory;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Phase 2 screens fed by Phase 3 manufacturing data: BIR WIP tab, replenishment Make rows, lot trace and
 * recall through production, approvals vs production documents, WIP in stock valuation, item BOM, badges.
 */
class CrossFeatureIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private Item $fg;

    private Item $rm;

    private WorkCenter $center;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
        $this->features(on: [Feature::Lots, Feature::AdjustmentApproval]);

        // 10 FG per batch from 20 RM (lot tracked, 10 each), 1 h at 100/h labour + 50/h overhead.
        $this->rm = Item::factory()->lotTracked()->create(['sku' => 'RM-L', 'name' => 'Lot flour', 'item_class' => ItemClass::RawMaterial, 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->fg = Item::factory()->lotTracked()->create(['sku' => 'FG-L', 'name' => 'Lot bread', 'item_class' => ItemClass::FinishedGood, 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->receive($this->rm, '100', '10', lotNo: 'RM-LOT-1');
        $this->center = $this->workCenter('WC-1', '100', '50');
        $this->bom($this->fg, '10', [[$this->rm, '20']], [[$this->center, '1']]);
    }

    /** Released order for 10 FG with all 20 RM issued (WIP 200). */
    private function inProgress(string $qty = '10'): ProductionOrder
    {
        $order = $this->orders()->release($this->order($this->fg, $qty), $this->planner);
        $material = $order->materials()->where('item_id', $this->rm->id)->valueOrFail('id');

        return $this->orders()->issue($order, $this->planner, [['material_id' => $material, 'qty' => '20']]);
    }

    private function componentLot(): Lot
    {
        return Lot::query()->where('item_id', $this->rm->id)->where('lot_no', 'RM-LOT-1')->firstOrFail();
    }

    public function test_bir_wip_tab_lists_production_orders_in_process_with_their_wip_value(): void
    {
        $order = $this->inProgress();
        $this->order($this->fg, '5'); // draft: not in process

        $this->actingAs($this->planner)->get(route('inventory.reports.bir', ['year' => now()->year, 'tab' => 'wip']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/reports/bir')
                ->where('tabs.1.key', 'wip')
                ->where('tabs.1.count', 1)
                ->has('rows', 1)
                ->where('rows.0.code', $order->number)
                ->where('rows.0.description', 'FG-L · Lot bread')
                ->where('rows.0.closing', '10')
                ->where('rows.0.total', Format::money('200'))
                ->where('total', Format::money('200')));

        // The closed order leaves the WIP tab.
        $this->orders()->output($order, $this->planner, ['good_qty' => '10']);
        $this->orders()->close($order->refresh(), $this->planner);
        $this->assertSame([], app(InventoryReportService::class)->birList((int) now()->year)['wip']);
    }

    public function test_replenishment_make_rows_create_draft_production_orders(): void
    {
        $rule = ReorderRule::query()->create([
            'company_id' => $this->fg->company_id,
            'item_id' => $this->fg->id,
            'warehouse_id' => $this->stock->warehouse_id,
            'min_qty' => '50',
            'max_qty' => '100',
            'multiple' => '10',
            'replenish_by' => ReplenishBy::Production,
        ]);
        $noBom = $this->item('FG-NOBOM', ItemClass::FinishedGood);
        $skipped = ReorderRule::query()->create([
            'company_id' => $noBom->company_id,
            'item_id' => $noBom->id,
            'warehouse_id' => $this->stock->warehouse_id,
            'min_qty' => '5',
            'max_qty' => '10',
            'multiple' => '1',
            'replenish_by' => ReplenishBy::Production,
        ]);

        $this->actingAs($this->planner)->get(route('inventory.replenishment.index', ['source' => 'make']))
            ->assertInertia(fn (Assert $page) => $page
                ->where('can.produce', true)
                ->has('rows', 2)
                ->where('rows.0.source', 'make')
                ->where('rows.0.suggested', '100'));

        $this->actingAs($this->planner)
            ->post(route('inventory.replenishment.production-orders'), ['rule_ids' => [$rule->id, $skipped->id]])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $order = ProductionOrder::query()->where('item_id', $this->fg->id)->sole();
        $this->assertSame(ProductionOrderStatus::Draft, $order->status);
        $this->assertSame('100.0000', $order->planned_qty);
        $this->assertSame($this->stock->id, $order->output_location_id);
        $this->assertFalse(ProductionOrder::query()->where('item_id', $noBom->id)->exists());

        // The draft is incoming supply now: the FG row is gone, the badge drops to the BOM-less item.
        $this->actingAs($this->planner)->get(route('inventory.replenishment.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.sku', 'FG-NOBOM')
                ->where('navBadges.replen', 1));

        // Clerks cannot create production orders; with manufacturing off the action does not exist.
        $this->actingAs($this->clerk)->post(route('inventory.replenishment.production-orders'), ['rule_ids' => [$rule->id]])->assertForbidden();
        $this->features(off: [Feature::Manufacturing]);
        $this->actingAs($this->planner)->post(route('inventory.replenishment.production-orders'), ['rule_ids' => [$rule->id]])->assertNotFound();
    }

    public function test_lot_trace_reaches_component_lots_and_a_recall_blocks_lots_made_from_them(): void
    {
        $order = $this->inProgress();
        $this->orders()->output($order, $this->planner, ['good_qty' => '5']);
        $first = Lot::query()->where('item_id', $this->fg->id)->sole();

        $trace = app(LotTraceService::class)->trace($first);
        $this->assertSame($order->number, $trace['made_by'][0]['source'] ?? null);
        $this->assertSame(['RM-LOT-1'], array_values(array_unique(array_column($trace['backward'], 'lot'))));

        // Recall of the component blocks the finished lot made from it.
        $result = app(LotTraceService::class)->recall($this->componentLot(), $this->manager);
        $this->assertEqualsCanonicalizing(['RM-LOT-1', $first->lot_no], $result['lots']);
        $this->assertSame(LotStatus::Blocked, $first->refresh()->qc_status);
        $this->assertSame(['RM-LOT-1'], app(LotTraceService::class)->trace($first)['blocked_components']);

        // Output posted after the recall, from material already issued, is born blocked.
        $this->orders()->output($order->refresh(), $this->planner, ['good_qty' => '5']);
        $second = Lot::query()->where('item_id', $this->fg->id)->whereKeyNot($first->id)->sole();
        $this->assertSame(LotStatus::Blocked, $second->qc_status);
    }

    public function test_production_documents_never_wait_in_the_approvals_inbox(): void
    {
        $order = $this->inProgress();
        $this->orders()->output($order, $this->planner, ['good_qty' => '10']);
        $documents = StockDocument::query()->where('source_type', $order->getMorphClass())->where('source_id', $order->id)->get();

        $this->assertCount(2, $documents);
        $this->assertTrue($documents->every(fn (StockDocument $document): bool => $document->status === DocumentStatus::Posted));

        $adjustment = app(DocumentService::class)->submit($this->draft(DocumentType::Adjustment, [[
            'item_id' => $this->rm->id, 'qty' => '1', 'uom_id' => $this->rm->base_uom_id, 'direction' => 'loss', 'from_location_id' => $this->stock->id, 'lot_id' => $this->componentLot()->id,
        ]]), $this->clerk);

        // Inbox, its count and the sidebar badge agree: only the adjustment waits.
        $this->actingAs($this->manager)->get(route('inventory.approvals.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->has('rows', 1)
                ->where('rows.0.number', $adjustment->number)
                ->where('counts.waiting', 1)
                ->where('navBadges.approvals', 1));

        // A production document is not approvable or rejectable through the inbox.
        $issue = $documents->firstOrFail(fn (StockDocument $document): bool => $document->doc_type === DocumentType::ProductionIssue);
        $this->actingAs($this->manager)->post(route('inventory.approvals.approve', $issue), ['idempotency_key' => 'x'])->assertNotFound();
        $this->actingAs($this->manager)->post(route('inventory.approvals.reject', $issue), ['comment' => 'no'])->assertNotFound();
        $this->actingAs($this->manager)->get(route('inventory.approvals.index', ['document' => $issue->id]))
            ->assertInertia(fn (Assert $page) => $page->where('selected.number', $adjustment->number));
    }

    public function test_stock_valuation_includes_wip_and_still_reconciles_to_the_gl(): void
    {
        $order = $this->inProgress();
        $operation = $order->operations()->valueOrFail('id');
        $this->orders()->bookHours($order, $this->planner, [['id' => $operation, 'actual_hours' => '1']]);

        // RM left: 80 × 10 = 800. WIP: 200 material + 100 labour + 50 overhead = 350.
        $valuation = app(InventoryReportService::class)->valuation(now()->toDateString(), null, 'category');
        $this->assertTrue($valuation['wip']->isEqualTo('350'));
        $this->assertTrue($valuation['total']->isEqualTo('1150'));
        $this->assertTrue($valuation['gl_balance']->isEqualTo($valuation['total']));

        $this->actingAs($this->planner)->get(route('inventory.reports.valuation'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/reports/valuation')
                ->where('kpis.inventory_value', Format::money('1150'))
                ->where('kpis.wip_value', Format::money('350'))
                ->where('kpis.wip_orders', 1)
                ->where('kpis.gl_matches', true)
                ->where('groups', fn ($groups): bool => collect($groups)->contains(fn (array $group): bool => $group['label'] === 'Work in process' && $group['value'] === Format::money('350'))));

        // Before the order existed, there was no WIP.
        $this->assertTrue(app(InventoryReportService::class)->valuation(now()->subYear()->toDateString(), null, 'category')['wip']->isZero());
        $this->assertTrue(BigDecimal::of('350')->isEqualTo(app(InventoryReportService::class)->wipAsOf(now()->toDateString())[$order->id] ?? '0'));
    }

    public function test_item_detail_shows_the_active_bom_only_with_manufacturing_on_and_visible(): void
    {
        $this->actingAs($this->planner)->get(route('inventory.items.show', $this->fg))
            ->assertInertia(fn (Assert $page) => $page
                ->where('bom.code', BomService::activeFor($this->fg->id)?->code)
                ->where('bom.version', 1)
                ->where('bom.output_qty', '10'));

        $this->actingAs($this->planner)->get(route('inventory.items.show', $this->rm))
            ->assertInertia(fn (Assert $page) => $page->where('bom', null));

        $this->actingAs($this->userWith(['inventory.items.view']))->get(route('inventory.items.show', $this->fg))
            ->assertInertia(fn (Assert $page) => $page->where('bom', null));

        $this->features(off: [Feature::Manufacturing]);
        $this->actingAs($this->planner)->get(route('inventory.items.show', $this->fg))
            ->assertInertia(fn (Assert $page) => $page->where('bom', null));
    }

    public function test_sidebar_production_badge_counts_orders_on_the_floor(): void
    {
        $this->order($this->fg, '5'); // draft
        $this->inProgress();
        $this->orders()->release($this->order($this->fg, '5'), $this->planner);

        $this->actingAs($this->planner)->get(route('inventory.overview'))
            ->assertInertia(fn (Assert $page) => $page->where('navBadges.production', 2));

        // Users who cannot see manufacturing, or with the feature off, get no count.
        $this->actingAs($this->clerk)->get(route('inventory.overview'))
            ->assertInertia(fn (Assert $page) => $page->where('navBadges.production', 0));
        $this->features(off: [Feature::Manufacturing]);
        $this->actingAs($this->planner)->get(route('inventory.overview'))
            ->assertInertia(fn (Assert $page) => $page->where('navBadges.production', 0));
    }
}
