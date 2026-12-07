<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Manufacturing\BomService;
use App\Models\ProductionOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ManufacturingPagesTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
    }

    public function test_every_manufacturing_route_answers_404_while_the_feature_is_off(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $bom = $this->bom($fg, '1', [[$rm, '1']]);
        $order = $this->order($fg, '1');
        $center = $this->workCenter();
        $this->features(off: [Feature::Manufacturing]);
        $admin = User::factory()->admin()->create();
        $checked = 0;

        foreach (Route::getRoutes()->getRoutes() as $route) {
            $name = (string) $route->getName();

            if (! str_starts_with($name, 'manufacturing.')) {
                continue;
            }

            $parameters = array_intersect_key(['bom' => $bom, 'order' => $order, 'workCenter' => $center, 'item' => $fg], array_flip($route->parameterNames()));
            $this->actingAs($admin)->call($route->methods()[0], route($name, $parameters))->assertNotFound();
            $checked++;
        }

        $this->assertSame(26, $checked);
    }

    public function test_the_sidebar_hides_manufacturing_entries_behind_the_feature(): void
    {
        $source = (string) file_get_contents(base_path('resources/js/lib/navigation.ts'));
        preg_match_all("/group: 'Manufacturing',[^}]*?permission: '([^']+)',\s*feature: '([^']+)'/s", $source, $matches);

        $this->assertCount(4, $matches[0]);
        $this->assertSame(['manufacturing', 'manufacturing', 'manufacturing', 'manufacturing'], $matches[2]);
    }

    public function test_bom_pages_render(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $center = $this->workCenter();
        $bom = $this->bom($fg, '10', [[$rm, '20', '2']], [[$center, '1.5']]);

        $this->actingAs($this->planner)->get(route('manufacturing.boms.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/boms/index')
                ->where('statusCounts.active', 1)
                ->where('boms.0.code', 'BOM-FG-1')
                ->where('boms.0.components', 1));

        $this->actingAs($this->planner)->get(route('manufacturing.boms.show', $bom))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/boms/show')
                ->where('bom.status', 'active')
                ->where('bom.lines.0.sku', 'RM-1')
                ->where('bom.operations.0.code', 'WC-1')
                ->where('rollUp.labour', '150.00')
                ->where('versions.0.version', 1)
                ->where('can.createOrder', true));

        $this->actingAs($this->planner)->get(route('manufacturing.boms.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/boms/show')->where('bom', null));
    }

    public function test_order_pages_render_board_rows_and_detail(): void
    {
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $this->receive($rm, '5', '10');
        $center = $this->workCenter();
        $this->bom($fg, '1', [[$rm, '2']], [[$center, '1']]);
        $order = $this->orders()->release($this->order($fg, '4'), $this->planner); // needs 8, 5 on hand

        $this->actingAs($this->planner)->get(route('manufacturing.orders.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/orders/index')
                ->where('orders.0.number', $order->number)
                ->where('orders.0.status', 'released')
                ->where('orders.0.note', 'Short: rm-1 name 3 pcs')
                ->where('kpis.open', 1)
                ->where('kpis.short', 1)
                ->where('statusCounts.released', 1)
                ->where('kpis.wip_value', '0.00'));

        $this->actingAs($this->planner)->get(route('manufacturing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/orders/show')
                ->where('order.number', $order->number)
                ->where('order.bom.snapshot', true)
                ->where('materials.0.required', '8')
                ->where('materials.0.reserved', '5')
                ->where('materials.0.status_label', 'Short 3')
                ->where('operations.0.work_center', 'WC-1')
                ->where('cost.planned.labour', '400.00')
                ->where('can.complete', true));

        $this->actingAs($this->planner)->get(route('manufacturing.orders.create', ['item' => $fg->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/orders/show')->where('order', null)->where('defaults.item_id', $fg->id)->where('options.items.0.sku', 'FG-1'));
    }

    public function test_work_center_page_shows_load_and_bottleneck_and_saves(): void
    {
        $center = $this->workCenter('WC-1', '100', '50', '1', '100'); // 6 h per week
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $rm = $this->item('RM-1');
        $this->bom($fg, '1', [[$rm, '1']], [[$center, '6']]);
        $this->order($fg, '1', CarbonImmutable::today()->startOfWeek(CarbonImmutable::MONDAY)->toDateString());
        $viewer = $this->userWith(['manufacturing.view']);

        $this->actingAs($viewer)->get(route('manufacturing.work-centers.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('manufacturing/work-centers/index')
                ->where('workCenters.0.code', 'WC-1')
                ->where('workCenters.0.cost_per_hour', null)
                ->where('workCenters.0.used_by.0.label', 'FG-1 name (BOM-FG-1 v1)')
                ->where('can.manage', false));

        $order = ProductionOrder::query()->firstOrFail();
        $this->orders()->release($order, $this->planner);

        $this->actingAs($this->planner)->get(route('manufacturing.work-centers.index'))
            ->assertInertia(fn (Assert $page) => $page->where('workCenters.0.load_pct', 100)->where('workCenters.0.bottleneck', true)->where('workCenters.0.cost_per_hour', '100'));

        $this->actingAs($this->planner)->put(route('manufacturing.work-centers.update', $center), [
            'code' => 'WC-1', 'name' => 'Filling', 'cost_per_hour' => '120', 'overhead_per_hour' => '40', 'capacity_hours_per_day' => '16', 'efficiency_pct' => '90',
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame('120.0000', $center->refresh()->cost_per_hour);
        $this->assertSame('90.00', $center->efficiency_pct);
        $this->assertNotNull(BomService::activeFor($fg->id));
    }
}
