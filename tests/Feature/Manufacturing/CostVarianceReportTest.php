<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\ItemClass;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\WorkCenter;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class CostVarianceReportTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private WorkCenter $center;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpManufacturing();
        $this->withoutVite();
        $this->center = $this->workCenter('WC-1', '100', '50');
    }

    /** FG at standard 35: 2 RM (10) + 0.1 h; order of 10 issued 18, 10 good + 1 normal scrap, 1.5 h → variance 55. */
    private function closedStandardOrder(string $sku = 'FG-STD'): ProductionOrder
    {
        $rm = $this->item('RM-'.$sku);
        $this->receive($rm, '100', '10');
        $product = $this->item($sku, ItemClass::FinishedGood);
        $product->forceFill(['costing_method' => 'standard', 'standard_cost' => '35'])->save();
        $this->bom($product, '1', [[$rm, '2']], [[$this->center, '0.1']]);
        $order = $this->orders()->release($this->order($product, '10'), $this->planner);
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $order->materials()->valueOrFail('id'), 'qty' => '18']]);
        $order = $this->orders()->bookHours($order, $this->planner, [['id' => $order->operations()->valueOrFail('id'), 'actual_hours' => '1.5']]);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '9', 'scrap_qty' => '1', 'scrap_kind' => 'normal']);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '1']);

        return $this->orders()->close($order, $this->planner);
    }

    public function test_the_report_shows_kpis_orders_and_the_breakdown_by_cause(): void
    {
        $order = $this->closedStandardOrder();
        $ppvItem = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($ppvItem, '10', '12');

        $this->actingAs($this->manager)->get(route('inventory.reports.cost-variance'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('inventory/reports/cost-variance')
                ->where('kpis.standard', '350.00')
                ->where('kpis.actual', '405.00')
                ->where('kpis.variance', '-55.00')
                ->where('kpis.variance_tone', 'danger')
                ->where('kpis.variance_percent', '15.71')
                ->where('kpis.order_count', 1)
                ->where('kpis.ppv', '-20.00')
                ->where('kpis.ppv_account', '5180')
                ->where('orders.0', [
                    'id' => $order->id,
                    'number' => $order->number,
                    'product' => 'FG-STD name',
                    'good_qty' => '10 pcs',
                    'standard' => '350.00',
                    'actual' => '405.00',
                    'variance' => '-55.00',
                    'tone' => 'danger',
                ])
                ->where('breakdown.order.number', $order->number)
                ->where('breakdown.standard_unit_cost', '35.00')
                ->where('breakdown.is_standard', true)
                ->has('breakdown.rows', 4)
                ->where('breakdown.rows.0', ['cause' => 'Material usage', 'detail' => 'RM-FG-STD name 18 pcs used vs 22 pcs standard', 'account' => '5181', 'amount' => '40.00', 'tone' => 'success'])
                ->where('breakdown.rows.2.account', '5183')
                ->where('breakdown.total', '-55.00'));
    }

    public function test_amounts_are_hidden_without_cost_visibility(): void
    {
        $this->closedStandardOrder();
        $viewer = User::factory()->withRole('viewer')->create();

        $this->actingAs($viewer)->get(route('inventory.reports.cost-variance'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.standard', null)
                ->where('kpis.ppv', null)
                ->where('orders.0.variance', null)
                ->where('orders.0.tone', 'danger')
                ->where('breakdown.rows.0.amount', null));
    }

    public function test_filters_by_period_product_and_work_center(): void
    {
        $order = $this->closedStandardOrder();
        $other = $this->workCenter('WC-2');

        $this->actingAs($this->manager)->get(route('inventory.reports.cost-variance', ['item' => $order->item_id, 'work_center' => $this->center->id]))
            ->assertInertia(fn (Assert $page) => $page->has('orders', 1));
        $this->actingAs($this->manager)->get(route('inventory.reports.cost-variance', ['work_center' => $other->id]))
            ->assertInertia(fn (Assert $page) => $page->has('orders', 0)->where('breakdown', null));
        $this->actingAs($this->manager)->get(route('inventory.reports.cost-variance', ['period' => now()->subMonths(2)->format('Y-m')]))
            ->assertInertia(fn (Assert $page) => $page->has('orders', 0)->where('kpis.order_count', 0));
    }

    public function test_the_report_exports_xlsx(): void
    {
        $this->closedStandardOrder();

        $this->actingAs($this->manager)->get(route('inventory.reports.cost-variance-export'))
            ->assertOk()
            ->assertDownload('cost-variance-'.now()->format('Y-m').'.xlsx');
    }
}
