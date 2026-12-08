<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\ItemClass;
use App\Manufacturing\Enums\VarianceCause;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderVariance;
use App\Models\StockMove;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class ProductionVarianceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private Item $rm;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpManufacturing();
        $this->rm = $this->item('RM-V');
        $this->receive($this->rm, '100', '10');
    }

    /**
     * FG: 1 unit = 2 RM-V (at 10) + 0.1 h on WC-1 (100/h labour, 50/h overhead) → roll-up 35 per unit.
     * Order of 10: issue 18, output 9 good + 1 normal scrap, 1.5 h booked.
     */
    private function closedOrder(Item $product): ProductionOrder
    {
        $center = $this->workCenter('WC-1', '100', '50');
        $this->bom($product, '1', [[$this->rm, '2']], [[$center, '0.1']]);
        $order = $this->orders()->release($this->order($product, '10'), $this->planner);
        $material = $order->materials()->valueOrFail('id');
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $material, 'qty' => '18']]);
        $order = $this->orders()->bookHours($order, $this->planner, [['id' => $order->operations()->valueOrFail('id'), 'actual_hours' => '1.5']]);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '9', 'scrap_qty' => '1', 'scrap_kind' => 'normal']);
        $order = $this->orders()->output($order, $this->planner, ['good_qty' => '1']);

        return $this->orders()->close($order, $this->planner);
    }

    /** @return array<string, array{string, string}> cause => [account, amount] */
    private function variances(ProductionOrder $order): array
    {
        $rows = [];

        foreach (ProductionOrderVariance::query()->where('production_order_id', $order->id)->orderBy('id')->get() as $row) {
            $rows[$row->cause->value] = [$row->account, $row->amount];
        }

        return $rows;
    }

    public function test_standard_output_posts_at_standard_and_close_splits_the_variance_by_cause(): void
    {
        $product = $this->item('FG-STD', ItemClass::FinishedGood);
        $product->forceFill(['costing_method' => 'standard', 'standard_cost' => '35'])->save();

        $order = $this->closedOrder($product);

        // Output at standard: 10 good × 35.
        $this->assertSame('350.0000', $order->output_value);
        $this->assertSame('35.000000', StockMove::query()->where('item_id', $product->id)->value('unit_cost'));

        // Units started 11 (10 good + 1 scrap): material std 22 × 10 = 220 vs 18 used (180) → −40 favourable;
        // yield 1 × 35 = 35; labour 150 − 1.1 h × 100 = 40; overhead 75 − 1.1 h × 50 = 20. Total 405 − 350 = 55.
        $this->assertSame('55.0000', $order->variance);
        $this->assertSame([
            'material_usage' => ['5181', '-40.0000'],
            'yield_scrap' => ['5182', '35.0000'],
            'labour_efficiency' => ['5183', '40.0000'],
            'overhead' => ['5184', '20.0000'],
        ], $this->variances($order));

        $journals = $this->orderJournals($order);
        $this->assertContains(['1160', '5181', '40.0000'], $journals);
        $this->assertContains(['5182', '1160', '35.0000'], $journals);
        $this->assertContains(['5183', '1160', '40.0000'], $journals);
        $this->assertContains(['5184', '1160', '20.0000'], $journals);
        $this->assertNotContains('5185', array_merge(...$journals));
        $this->assertSame('RM-V name 18 pcs used vs 22 pcs standard', ProductionOrderVariance::query()->where('production_order_id', $order->id)->where('cause', 'material_usage')->value('detail'));
    }

    public function test_the_residual_goes_to_material_usage_and_rows_add_up_to_the_variance(): void
    {
        $product = $this->item('FG-STD40', ItemClass::FinishedGood);
        $product->forceFill(['costing_method' => 'standard', 'standard_cost' => '40'])->save();

        $order = $this->closedOrder($product);

        $sum = ProductionOrderVariance::query()->where('production_order_id', $order->id)->get()
            ->reduce(fn (BigDecimal $total, ProductionOrderVariance $row): BigDecimal => $total->plus($row->amount), BigDecimal::zero());
        $this->assertSame($order->variance, (string) $sum->toScale(4));
        // 405 − 400 = 5; yield 40, labour 40, overhead 20 → usage = 5 − 100 = −95.
        $this->assertSame(['5181', '-95.0000'], $this->variances($order)['material_usage']);
    }

    public function test_moving_average_output_keeps_one_production_variance_row(): void
    {
        $product = $this->item('FG-AVG', ItemClass::FinishedGood);

        $order = $this->closedOrder($product);

        $this->assertSame([VarianceCause::Production->value => ['5185', $order->variance]], $this->variances($order));
        $this->assertContains(['5185', '1160', $order->variance], $this->orderJournals($order));
    }
}
