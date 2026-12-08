<?php

namespace Tests\Feature\Manufacturing;

use App\Inventory\Enums\ItemClass;
use App\Inventory\StockCountService;
use App\Models\Bom;
use App\Models\Item;
use App\Models\Lot;
use App\Models\ProductionOrder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

/** Every Phase 2/3 page hides cost amounts from users without inventory.costs.view. */
class Phase23CostLeakTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
    }

    /** @return list<string> */
    private function leaks(mixed $data, string $path = ''): array
    {
        $found = [];

        if (is_array($data)) {
            foreach ($data as $key => $value) {
                $here = $path.'.'.$key;

                $named = is_string($key) && (preg_match('/cost(?!ing)|amount|(?<!with_)variance|price|rollup|applied|nrv|allowance|wip_value|inventory_value|write_down|gl_balance|slow_value|per_hour/i', $key) === 1 || $here === '.total');

                // Booleans are feature switches / flags (e.g. purchasing.features.supplier_price_lists), never amounts.
                if ($named && $value !== null && ! is_bool($value) && $value !== []) {
                    $found[] = $here.' = '.json_encode($value);
                }

                array_push($found, ...$this->leaks($value, $here));
            }
        }

        return $found;
    }

    public function test_pages_hide_costs_without_the_costs_permission(): void
    {
        $fg = $this->item('FG-L', ItemClass::FinishedGood);
        $rm = Item::factory()->lotTracked()->create(['sku' => 'RM-L', 'item_class' => ItemClass::RawMaterial]);
        $this->receive($rm, '100', '7', lotNo: 'LL-1', expiry: now()->addYear()->toDateString());
        $center = $this->workCenter('WC-L', '90', '40');
        $this->bom($fg, '1', [[$rm, '2']], [[$center, '1']]);
        $order = $this->orders()->release($this->order($fg, '5'), $this->planner);
        $order = $this->orders()->issue($order, $this->planner, [['material_id' => $order->materials()->valueOrFail('id'), 'qty' => '10']]);
        $this->orders()->bookHours($order, $this->planner, [['id' => $order->operations()->valueOrFail('id'), 'actual_hours' => '2']]);
        $this->orders()->output($order, $this->planner, ['good_qty' => '2']);
        $counts = app(StockCountService::class);
        $count = $counts->create($this->clerk, ['name' => 'C', 'count_type' => 'full', 'warehouse_id' => (int) $this->stock->warehouse_id]);
        $counts->start($count, $this->clerk);
        $user = $this->userWith(['inventory.items.view', 'inventory.documents.create', 'inventory.reports.view', 'inventory.counts.approve', 'inventory.qc.release', 'manufacturing.view', 'manufacturing.bom.manage', 'manufacturing.orders.manage', 'manufacturing.orders.complete']);
        $lot = Lot::query()->where('lot_no', 'LL-1')->firstOrFail();
        $urls = [
            route('inventory.counts.index'),
            route('inventory.counts.show', $count),
            route('inventory.approvals.index'),
            route('inventory.lots.index', ['lot' => $lot->id]),
            route('inventory.qc.index'),
            route('inventory.replenishment.index'),
            route('inventory.reports.valuation'),
            route('inventory.reports.bir'),
            route('inventory.reports.bir', ['tab' => 'wip']),
            route('inventory.reports.book'),
            route('inventory.items.show', $fg),
            route('inventory.items.show', $rm),
            route('manufacturing.boms.index'),
            route('manufacturing.boms.show', Bom::query()->firstOrFail()),
            route('manufacturing.orders.index'),
            route('manufacturing.orders.show', ProductionOrder::query()->firstOrFail()),
            route('manufacturing.work-centers.index'),
        ];
        $report = [];

        foreach ($urls as $url) {
            $response = $this->actingAs($user)->get($url);
            $response->assertOk();
            $props = $response->viewData('page')['props'] ?? [];
            unset($props['auth'], $props['errors'], $props['flash'], $props['navBadges']);

            foreach ($this->leaks($props) as $leak) {
                $report[] = parse_url($url, PHP_URL_PATH).' '.$leak;
            }
        }

        $this->assertSame([], $report, implode("\n", $report));
    }
}
