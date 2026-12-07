<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Planning\LotSizing;
use App\Inventory\Planning\MaterialPlanningService;
use App\Inventory\Planning\PlanningException;
use App\Inventory\Planning\SupplySource;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\DemandForecast;
use App\Models\Item;
use App\Models\MrpBucket;
use App\Models\MrpPlannedOrder;
use App\Models\MrpRun;
use App\Models\ProductionOrder;
use App\Models\Warehouse;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class MaterialPlanningTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private Warehouse $warehouse;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-12-07 09:00'));
        $this->withoutVite();
        $this->setUpManufacturing();
        $this->warehouse = Warehouse::query()->findOrFail($this->stock->warehouse_id);
    }

    public function test_low_level_codes_are_recomputed_when_a_bom_is_activated_or_archived(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $sf = $this->item('SF-1', ItemClass::SemiFinished);
        $rm = $this->item('RM-1');
        $this->bom($sf, '1', [[$rm, '2']]);
        $this->assertSame([0, 1], [$sf->refresh()->low_level_code, $rm->refresh()->low_level_code]);

        $fgBom = $this->bom($fg, '1', [[$sf, '1'], [$rm, '1']]);
        $this->assertSame([0, 1, 2], [$fg->refresh()->low_level_code, $sf->refresh()->low_level_code, $rm->refresh()->low_level_code]);

        // v2 drops the semi-finished item; activating it archives v1 and the codes follow the active structure.
        $boms = app(BomService::class);
        $draft = $boms->newVersion($fgBom, $this->planner);
        $boms->update($draft, $this->planner, $this->bomData($fg, '1', [[$rm, '1']]));
        $boms->activate($draft, $this->planner);

        $this->assertSame([0, 0, 1], [$fg->refresh()->low_level_code, $sf->refresh()->low_level_code, $rm->refresh()->low_level_code]);
    }

    public function test_multi_level_explosion_applies_scrap_and_semi_finished_items_get_their_own_orders(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood, lead: 7);
        $sf = $this->planned('SF-1', ItemClass::SemiFinished, lead: 7);
        $rm = $this->planned('RM-1', lead: 3);
        $this->bom($sf, '1', [[$rm, '2']]);
        $this->bom($fg, '1', [[$sf, '1', '10']]);
        $this->forecast($fg, '2026-12-21', '10');

        $run = $this->runPlan();

        $this->assertSame(['0', '10', '0', '0'], $this->row($run, $fg, 'planned_release'));
        $this->assertSame('11', $this->row($run, $sf, 'gross')[1]);
        $this->assertSame('22', $this->row($run, $rm, 'gross')[0]);
        $orders = MrpPlannedOrder::query()->where('run_id', $run->id)->orderBy('level')->get();
        $this->assertSame([['FG-1', 'make', 0, '10.0000'], ['SF-1', 'make', 1, '11.0000'], ['RM-1', 'buy', 2, '22.0000']], $orders->map(fn (MrpPlannedOrder $order): array => [$order->item->sku ?? '', $order->type->value, $order->level, $order->qty])->all());
        $this->assertSame(PlanningException::Late, $orders[2]->exception);
    }

    public function test_phantom_items_explode_straight_through_without_planned_orders(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood);
        $phantom = $this->planned('PH-1', ItemClass::SemiFinished);
        $rm = $this->planned('RM-1');
        $this->bom($phantom, '1', [[$rm, '3']]);
        $this->bom($fg, '1', [[$phantom, '2', '0', 'manual', true]]);
        $this->forecast($fg, '2026-12-14', '5');

        $run = $this->runPlan();

        $orders = MrpPlannedOrder::query()->where('run_id', $run->id)->get();
        $this->assertSame(['FG-1' => '5.0000', 'RM-1' => '30.0000'], $orders->mapWithKeys(fn (MrpPlannedOrder $order): array => [$order->item->sku ?? '' => $order->qty])->sortKeys()->all());
        $this->assertFalse(MrpBucket::query()->where('run_id', $run->id)->where('item_id', $phantom->id)->exists());
    }

    public function test_open_production_orders_supply_and_component_demand_are_netted(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood);
        $rm = $this->planned('RM-1');
        $this->bom($fg, '1', [[$rm, '1']]);
        $this->receive($rm, '3', '10');
        $released = $this->orders()->release($this->order($fg, '5'), $this->planner); // reserves 3 of 5
        $this->order($fg, '4', '2026-12-14'); // draft: component demand from the active BOM

        $run = $this->runPlan(demand: 'orders_only');

        // RM: on hand 3 is reserved → available 0; demand = (5 − 3 reserved) + 4 = 6.
        $this->assertSame(['2', '4', '0', '0'], $this->row($run, $rm, 'gross'));
        $this->assertSame('0', $this->row($run, $rm, 'projected_on_hand')[0]);
        // FG: both orders are scheduled receipts nobody needs → cancel messages, no planned FG orders.
        $this->assertSame(['5', '4', '0', '0'], $this->row($run, $fg, 'scheduled_receipts'));
        $messages = MrpPlannedOrder::query()->where('run_id', $run->id)->whereNotNull('supply_type')->orderBy('supply_id')->get();
        $this->assertSame([[$released->id, 'cancel'], [$released->id + 1, 'cancel']], $messages->map(fn (MrpPlannedOrder $row): array => [$row->supply_id, $row->exception?->value])->all());
        $this->assertSame(0, MrpPlannedOrder::query()->where('run_id', $run->id)->where('item_id', $fg->id)->whereNull('supply_type')->count());
    }

    public function test_orders_only_ignores_the_forecast(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood);
        $this->bom($fg, '1', [[$this->planned('RM-1'), '1']]);
        $this->forecast($fg, '2026-12-14', '5');

        $this->assertSame(0, (int) ($this->runPlan(demand: 'orders_only')->stats['planned'] ?? -1));
        $this->assertSame(2, (int) ($this->runPlan()->stats['planned'] ?? -1));
    }

    public function test_draft_receipts_count_as_supply_until_a_supply_source_is_registered(): void
    {
        if (iterator_count(app()->tagged(SupplySource::TAG)) > 0) {
            $this->markTestSkipped('A supply source is registered (Purchasing module installed): draft receipts no longer count.');
        }

        $fg = $this->planned('FG-1', ItemClass::FinishedGood);
        $rm = $this->planned('RM-1');
        $this->bom($fg, '1', [[$rm, '1']]);
        $this->forecast($fg, '2026-12-14', '10');
        $this->draft(DocumentType::Receipt, [['item_id' => $rm->id, 'qty' => '6', 'uom_id' => $rm->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => '1']]);

        $this->assertSame('6', $this->row($this->runPlan(), $rm, 'scheduled_receipts')[0]);

        $this->app->instance('test.supply', new class($rm->id) implements SupplySource
        {
            public function __construct(private int $itemId) {}

            public function openSupply(int $itemId, CarbonImmutable $from, CarbonImmutable $to): array
            {
                return $itemId === $this->itemId ? [['date' => CarbonImmutable::parse('2026-12-15'), 'qty_base' => '4', 'source_type' => 'purchase_order_line', 'source_id' => 77]] : [];
            }
        });
        $this->app->tag(['test.supply'], SupplySource::TAG);

        $run = $this->runPlan();
        $this->assertSame(['0', '4', '0', '0'], $this->row($run, $rm, 'scheduled_receipts'));
        $this->assertSame('6.0000', MrpPlannedOrder::query()->where('run_id', $run->id)->where('item_id', $rm->id)->whereNull('supply_type')->value('qty'));
    }

    public function test_a_rerun_replaces_unfirmed_planned_orders_only(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood);
        $rm = $this->planned('RM-1');
        $this->bom($fg, '1', [[$rm, '1']]);
        $this->forecast($fg, '2026-12-14', '5');
        $this->forecast($fg, '2026-12-28', '7');
        $first = $this->runPlan();
        $make = MrpPlannedOrder::query()->where('run_id', $first->id)->where('item_id', $fg->id)->orderBy('due_date')->firstOrFail();
        app(MaterialPlanningService::class)->firmMake($this->planner, [$make->id]);

        $second = $this->runPlan();

        $this->assertSame([$make->id], MrpPlannedOrder::query()->where('run_id', $first->id)->pluck('id')->all());
        $this->assertNotNull($make->refresh()->firmed_at);
        $this->assertFalse(MrpBucket::query()->where('run_id', $first->id)->exists());
        // The firmed order is now a draft production order = scheduled receipt; only the second FG week is planned.
        $this->assertSame(['FG-1 2026-12-28', 'RM-1 2026-12-14', 'RM-1 2026-12-28'], MrpPlannedOrder::query()->where('run_id', $second->id)->whereNull('supply_type')->with('item')->orderBy('item_id')->orderBy('due_date')->get()
            ->map(fn (MrpPlannedOrder $order): string => ($order->item->sku ?? '').' '.$order->due_date->toDateString())->all());
        $this->assertSame('5', $this->row($second, $fg, 'scheduled_receipts')[1]);
    }

    public function test_firm_make_creates_draft_production_orders(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood, lead: 7);
        $this->bom($fg, '1', [[$this->planned('RM-1'), '1']]);
        $this->forecast($fg, '2026-12-21', '12');
        $run = $this->runPlan();
        $planned = MrpPlannedOrder::query()->where('run_id', $run->id)->where('type', 'make')->firstOrFail();

        $this->actingAs($this->planner)
            ->post(route('manufacturing.planning.firm'), ['type' => 'make', 'ids' => [$planned->id]])
            ->assertRedirect(route('manufacturing.planning.index'))
            ->assertSessionHasNoErrors();

        $order = ProductionOrder::query()->sole();
        $this->assertSame(ProductionOrderStatus::Draft, $order->status);
        $this->assertSame([$fg->id, '12.0000', '2026-12-21', $this->stock->id], [$order->item_id, $order->planned_qty, $order->planned_date->toDateString(), $order->output_location_id]);
        $planned->refresh();
        $this->assertSame(['production_order', $order->id, $this->planner->id], [$planned->firmed_as_type, $planned->firmed_as_id, $planned->firmed_by]);

        // Firming twice does nothing.
        $this->actingAs($this->planner)->post(route('manufacturing.planning.firm'), ['type' => 'make', 'ids' => [$planned->id]]);
        $this->assertSame(1, ProductionOrder::query()->count());
    }

    public function test_firm_buy_hands_the_lines_to_the_purchase_request_service(): void
    {
        $fake = new class
        {
            /** @var list<array{lines: list<array<string, mixed>>, source: string}> */
            public array $calls = [];

            /** @param  list<array<string, mixed>>  $lines */
            public function createFromSuggestions(array $lines, string $source): object
            {
                $this->calls[] = ['lines' => $lines, 'source' => $source];

                return (object) ['id' => 501];
            }
        };
        $this->app->instance(MaterialPlanningService::PURCHASE_REQUESTS, $fake);
        $fg = $this->planned('FG-1', ItemClass::FinishedGood);
        $rm = $this->planned('RM-1');
        $rm->average_cost = '12.5';
        $rm->save();
        $this->bom($fg, '1', [[$rm, '2']]);
        $this->forecast($fg, '2026-12-14', '3');
        $run = $this->runPlan();
        $buy = MrpPlannedOrder::query()->where('run_id', $run->id)->where('type', 'buy')->firstOrFail();

        // Needs purchasing.requests.manage on top of manufacturing.planning.run.
        $this->actingAs($this->userWith(['manufacturing.planning.run']))
            ->post(route('manufacturing.planning.firm'), ['type' => 'buy', 'ids' => [$buy->id]])
            ->assertForbidden();

        $this->actingAs($this->planner)
            ->post(route('manufacturing.planning.firm'), ['type' => 'buy', 'ids' => [$buy->id]])
            ->assertSessionHasNoErrors();

        $this->assertCount(1, $fake->calls);
        $this->assertSame('planning', $fake->calls[0]['source']);
        $this->assertSame([
            'item_id' => $rm->id,
            'warehouse_id' => $this->warehouse->id,
            'qty' => '6',
            'uom_id' => $rm->base_uom_id,
            'needed_by' => '2026-12-14',
            'est_unit_cost' => '12.5',
            'source_type' => 'mrp_planned_order',
            'source_id' => $buy->id,
        ], $fake->calls[0]['lines'][0]);
        $this->assertSame(['purchase_request', 501], [$buy->refresh()->firmed_as_type, $buy->firmed_as_id]);
    }

    public function test_firm_buy_is_disabled_without_the_purchasing_module(): void
    {
        if (MaterialPlanningService::canFirmBuy()) {
            $this->markTestSkipped('The Purchasing module is installed: firm Buy is enabled (covered by the fake-service test).');
        }

        $this->assertFalse(MaterialPlanningService::canFirmBuy());

        $this->actingAs($this->planner)
            ->post(route('manufacturing.planning.firm'), ['type' => 'buy', 'ids' => [1]])
            ->assertSessionHasErrors('ids');

        $this->actingAs($this->planner)->get(route('manufacturing.planning.index'))
            ->assertInertia(fn (Assert $page) => $page->where('can.firmBuy', false)->where('can.firmBuyNote', fn (string $note): bool => str_contains($note, 'Purchasing module')));
    }

    public function test_the_page_runs_planning_and_shows_grids_planned_orders_and_exceptions(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood, lead: 7);
        $rm = $this->planned('RM-1');
        $this->bom($fg, '1', [[$rm, '2']]);
        $this->forecast($fg, '2026-12-14', '4');

        $this->actingAs($this->planner)
            ->post(route('manufacturing.planning.run'), ['horizon_weeks' => 8, 'demand_source' => 'forecast_and_orders', 'warehouse_id' => $this->warehouse->id])
            ->assertRedirect(route('manufacturing.planning.index'))
            ->assertSessionHasNoErrors();

        $this->actingAs($this->userWith(['manufacturing.view']))->get(route('manufacturing.planning.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('manufacturing/planning/index')
                ->where('run.horizon_weeks', 8)
                ->where('run.stats.planned', 2)
                ->has('weeks', 8)
                ->where('weeks.0.label', 'Wk 50')
                ->has('grids', 2)
                ->where('grids.0.sku', 'FG-1')
                ->where('grids.0.level', 0)
                ->where('grids.0.rows.planned_release.0', '4')
                ->where('grids.1.sku', 'RM-1')
                ->where('grids.1.rows.gross.0', '8')
                ->has('plannedOrders', 2)
                ->where('plannedOrders.0.exception', 'release_now')
                ->where('can.run', false));

        $this->actingAs($this->userWith(['manufacturing.view']))
            ->post(route('manufacturing.planning.run'), ['horizon_weeks' => 4, 'demand_source' => 'orders_only', 'warehouse_id' => $this->warehouse->id])
            ->assertForbidden();
    }

    public function test_the_run_validates_its_parameters(): void
    {
        $this->actingAs($this->planner)
            ->post(route('manufacturing.planning.run'), ['horizon_weeks' => 6, 'demand_source' => 'everything', 'warehouse_id' => 0])
            ->assertSessionHasErrors(['horizon_weeks', 'demand_source']);
        $this->assertSame(0, MrpRun::query()->count());
    }

    public function test_the_forecast_editor_and_planning_parameters_save(): void
    {
        $fg = $this->planned('FG-1', ItemClass::FinishedGood);

        $this->actingAs($this->planner)
            ->put(route('manufacturing.planning.forecasts.update'), ['item_id' => $fg->id, 'weeks' => [
                ['week_start' => '2026-12-14', 'qty' => '120'],
                ['week_start' => '2026-12-23', 'qty' => '80'],
                ['week_start' => '2026-12-28', 'qty' => ''],
            ]])
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-12-14' => '120.0000', '2026-12-21' => '80.0000'], DemandForecast::query()->orderBy('week_start')->get()->mapWithKeys(fn (DemandForecast $row): array => [$row->week_start->toDateString() => $row->qty])->all());

        $this->actingAs($this->planner)
            ->put(route('manufacturing.planning.forecasts.update'), ['item_id' => $fg->id, 'weeks' => [['week_start' => '2026-12-14', 'qty' => '0']]]);
        $this->assertSame(1, DemandForecast::query()->count());

        $this->actingAs($this->planner)
            ->put(route('manufacturing.planning.items.update', $fg), ['lead_time_days' => 5, 'safety_stock' => '200', 'lot_sizing' => 'moq_multiple', 'moq' => '500', 'order_multiple' => '50'])
            ->assertSessionHasNoErrors();
        $fg->refresh();
        $this->assertSame([5, '200.0000', LotSizing::MoqMultiple, '500.0000', '50.0000'], [$fg->lead_time_days, $fg->safety_stock, $fg->lot_sizing, $fg->moq, $fg->order_multiple]);

        $this->actingAs($this->planner)
            ->put(route('manufacturing.planning.items.update', $fg), ['lead_time_days' => 5, 'safety_stock' => '0', 'lot_sizing' => 'fixed'])
            ->assertSessionHasErrors('lot_size');
    }

    private function planned(string $sku, ItemClass $class = ItemClass::RawMaterial, int $lead = 0): Item
    {
        $item = $this->item($sku, $class);
        $item->lead_time_days = $lead;
        $item->save();

        return $item;
    }

    private function forecast(Item $item, string $week, string $qty): void
    {
        DemandForecast::query()->create(['company_id' => $item->company_id, 'item_id' => $item->id, 'week_start' => $week, 'qty' => $qty]);
    }

    private function runPlan(int $horizon = 4, string $demand = 'forecast_and_orders'): MrpRun
    {
        return app(MaterialPlanningService::class)->run($this->planner, $horizon, $demand, $this->warehouse);
    }

    /**
     * One grid row of an item, trailing zeros trimmed.
     *
     * @return list<string>
     */
    private function row(MrpRun $run, Item $item, string $key): array
    {
        return MrpBucket::query()->where('run_id', $run->id)->where('item_id', $item->id)->orderBy('week_start')->pluck($key)
            ->map(fn ($value): string => rtrim(rtrim((string) $value, '0'), '.'))->values()->all();
    }
}
