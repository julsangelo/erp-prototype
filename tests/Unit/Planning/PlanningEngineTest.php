<?php

namespace Tests\Unit\Planning;

use App\Inventory\Planning\LotSizing;
use App\Inventory\Planning\LowLevelCodes;
use App\Inventory\Planning\PlannedOrderType;
use App\Inventory\Planning\PlanningEngine;
use App\Inventory\Planning\PlanningException;
use App\Inventory\Planning\PlanningItem;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

/** The pure MRP-lite engine: no database, today is fixed (Monday 7 Dec 2026 = ISO week 50). */
class PlanningEngineTest extends TestCase
{
    private CarbonImmutable $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = CarbonImmutable::parse('2026-12-07');
    }

    public function test_low_level_codes_are_the_deepest_level_an_item_appears_at(): void
    {
        // 1 → 2 → 3, and 1 → 3 directly: 3 sits at level 2 (its deepest use), 4 is a lone root.
        $levels = LowLevelCodes::compute([1 => [2, 3], 2 => [3], 4 => []]);

        $this->assertSame([1 => 0, 2 => 1, 3 => 2, 4 => 0], $levels);
    }

    public function test_gross_to_net_per_bucket_with_safety_stock_and_a_fixed_batch(): void
    {
        // The mockup's FG-1001: available 7,920, safety 2,000, batch 4,800, lead time 1 week, 4,800 already on order.
        $plan = $this->plan(4, [new PlanningItem(
            id: 1,
            make: true,
            available: '7920',
            safetyStock: '2000',
            leadTimeDays: 7,
            lotSizing: LotSizing::Fixed,
            lotSize: '4800',
            demand: $this->weekly(['3600', '4200', '4800', '3900']),
            receipts: [['date' => $this->week(0), 'qty' => '4800', 'source_type' => 'production_order', 'source_id' => 9]],
        )]);

        $this->assertSame(['3600', '4200', '4800', '3900'], $this->column($plan, 1, 'gross'));
        $this->assertSame(['4800', '0', '0', '0'], $this->column($plan, 1, 'scheduled_receipts'));
        $this->assertSame(['9120', '4920', '4920', '5820'], $this->column($plan, 1, 'projected_on_hand'));
        $this->assertSame(['0', '0', '1880', '980'], $this->column($plan, 1, 'net'));
        $this->assertSame(['0', '0', '4800', '4800'], $this->column($plan, 1, 'planned_receipt'));
        $this->assertSame(['0', '4800', '4800', '0'], $this->column($plan, 1, 'planned_release'));
        $this->assertCount(2, $plan['orders']);
        $this->assertSame(PlannedOrderType::Make, $plan['orders'][0]['type']);
        $this->assertSame('2026-12-14', $plan['orders'][0]['release_date']->toDateString());
        $this->assertSame('2026-12-21', $plan['orders'][0]['due_date']->toDateString());
    }

    public function test_lot_sizing_rules(): void
    {
        $engine = new PlanningEngine;
        $net = BigDecimal::of('530.2');

        $this->assertSame('530.2000', (string) $engine->lotSize(new PlanningItem(id: 1), $net));
        $this->assertSame('531.0000', (string) $engine->lotSize(new PlanningItem(id: 1, precision: 0), $net));
        $this->assertSame('1000.0000', (string) $engine->lotSize(new PlanningItem(id: 1, lotSizing: LotSizing::Fixed, lotSize: '500'), $net));
        $this->assertSame('600.0000', (string) $engine->lotSize(new PlanningItem(id: 1, lotSizing: LotSizing::MoqMultiple, moq: '500', multiple: '100'), $net));
        $this->assertSame('500.0000', (string) $engine->lotSize(new PlanningItem(id: 1, lotSizing: LotSizing::MoqMultiple, moq: '500', multiple: '100'), BigDecimal::of('20')));
        // No batch size configured → lot for lot.
        $this->assertSame('530.2000', (string) $engine->lotSize(new PlanningItem(id: 1, lotSizing: LotSizing::Fixed), $net));
    }

    public function test_moq_lot_sizing_restores_safety_stock_bucket_by_bucket(): void
    {
        // Starts below safety (180 < 200): the shortfall is planned in week 1, then MOQ 500 lots follow the demand.
        $plan = $this->plan(4, [new PlanningItem(id: 2, available: '180', safetyStock: '200', lotSizing: LotSizing::MoqMultiple, moq: '500', demand: $this->weekly(['0', '420', '420', '0']))]);

        $this->assertSame(['20', '0', '360', '0'], $this->column($plan, 2, 'net'));
        $this->assertSame(['500', '0', '500', '0'], $this->column($plan, 2, 'planned_receipt'));
        $this->assertSame(['680', '260', '340', '340'], $this->column($plan, 2, 'projected_on_hand'));
        $this->assertSame([PlannedOrderType::Buy, PlannedOrderType::Buy], array_column($plan['orders'], 'type'));
    }

    public function test_lead_time_offsets_the_release_in_whole_weeks_rounded_up(): void
    {
        // 10 days → 2 weekly buckets.
        $plan = $this->plan(6, [new PlanningItem(id: 1, leadTimeDays: 10, demand: $this->weekly(['0', '0', '0', '0', '100']))]);

        $this->assertSame(['0', '0', '100', '0', '0', '0'], $this->column($plan, 1, 'planned_release'));
        $this->assertSame(['0', '0', '0', '0', '100', '0'], $this->column($plan, 1, 'planned_receipt'));
        $this->assertSame('2026-12-21', $plan['orders'][0]['release_date']->toDateString());
        $this->assertSame('2027-01-04', $plan['orders'][0]['due_date']->toDateString());
        $this->assertNull($plan['orders'][0]['exception']);

        // No lead time → released in the week it is due.
        $plan = $this->plan(4, [new PlanningItem(id: 1, demand: $this->weekly(['0', '0', '50']))]);
        $this->assertSame(['0', '0', '50', '0'], $this->column($plan, 1, 'planned_release'));
    }

    public function test_multi_level_explosion_by_low_level_code(): void
    {
        // FG (make, 1 wk) needs 2 SF per unit; SF (make, 1 wk) needs 1.05 RM (5% scrap folded in); RM is bought.
        // RM is also used directly by FG (0.5 per unit): it is planned once, after both parents.
        $plan = $this->plan(4, [
            new PlanningItem(id: 3, leadTimeDays: 3),
            new PlanningItem(id: 2, make: true, leadTimeDays: 7, components: [3 => '1.05']),
            new PlanningItem(id: 1, make: true, leadTimeDays: 7, components: [2 => '2', 3 => '0.5'], demand: $this->weekly(['0', '0', '10'])),
        ]);

        $this->assertSame([1 => 0, 2 => 1, 3 => 2], $plan['levels']);
        $this->assertSame(['0', '10', '0', '0'], $this->column($plan, 1, 'planned_release'));
        $this->assertSame(['0', '20', '0', '0'], $this->column($plan, 2, 'gross'));
        $this->assertSame(['20', '0', '0', '0'], $this->column($plan, 2, 'planned_release'));
        // RM: 20 × 1.05 = 21 in week 1 from SF, 10 × 0.5 = 5 in week 2 from FG.
        $this->assertSame(['21', '5', '0', '0'], $this->column($plan, 3, 'gross'));
        $this->assertSame([[1, 0], [2, 1], [3, 2], [3, 2]], array_map(fn (array $order): array => [$order['item_id'], $order['level']], $plan['orders']));
        $this->assertSame(PlanningException::ReleaseNow, $plan['orders'][1]['exception']);
    }

    public function test_past_due_demand_and_receipts_fall_into_the_first_bucket_and_beyond_horizon_is_ignored(): void
    {
        $plan = $this->plan(4, [new PlanningItem(
            id: 1,
            available: '10',
            demand: [
                ['date' => $this->today->subWeeks(3), 'qty' => '30'],
                ['date' => $this->today->subDay(), 'qty' => '5'],
                ['date' => $this->week(1)->addDays(4), 'qty' => '7'],
                ['date' => $this->week(4), 'qty' => '999'],
            ],
            receipts: [['date' => $this->today->subWeeks(2), 'qty' => '20', 'source_type' => 'stock_document', 'source_id' => 1]],
        )]);

        $this->assertSame(['35', '7', '0', '0'], $this->column($plan, 1, 'gross'));
        $this->assertSame(['20', '0', '0', '0'], $this->column($plan, 1, 'scheduled_receipts'));
        $this->assertSame(['5', '7', '0', '0'], $this->column($plan, 1, 'net'));
    }

    public function test_exceptions_release_now_late_cancel_and_reschedule(): void
    {
        $plan = $this->plan(4, [
            // Due in week 2 with one week lead time → released this week.
            new PlanningItem(id: 1, leadTimeDays: 7, demand: $this->weekly(['0', '10'])),
            // Due in week 2 with 17 days lead time → should have been released 3 days ago.
            new PlanningItem(id: 2, leadTimeDays: 17, demand: $this->weekly(['0', '0', '10'])),
            // Supply with no demand at all → cancel.
            new PlanningItem(id: 3, receipts: [['date' => $this->week(1), 'qty' => '50', 'source_type' => 'production_order', 'source_id' => 31]]),
            // Arrives in week 1 but first needed in week 3 → reschedule out.
            new PlanningItem(id: 4, available: '5', demand: $this->weekly(['0', '0', '20']), receipts: [['date' => $this->week(0), 'qty' => '20', 'source_type' => 'stock_document', 'source_id' => 41]]),
            // Arrives in week 4 but needed in week 2 → reschedule in (and a planned order covers the gap).
            new PlanningItem(id: 5, demand: $this->weekly(['0', '8']), receipts: [['date' => $this->week(3), 'qty' => '8', 'source_type' => 'purchase_order_line', 'source_id' => 51]]),
        ]);

        $byItem = [];

        foreach ($plan['orders'] as $order) {
            $byItem[$order['item_id']] = $order;
        }

        $this->assertSame(PlanningException::ReleaseNow, $byItem[1]['exception']);
        $this->assertSame(PlanningException::Late, $byItem[2]['exception']);
        $this->assertSame('Late by 3 d', $byItem[2]['exception_note']);
        $this->assertSame($this->today->toDateString(), $byItem[2]['release_date']->toDateString());
        $this->assertArrayNotHasKey(3, $byItem);

        $messages = [];

        foreach ($plan['supply'] as $message) {
            $messages[$message['item_id']] = [$message['exception'], $message['exception_note'], $message['source_type'], $message['source_id']];
        }

        $this->assertSame([
            3 => [PlanningException::Cancel, 'Not needed within the horizon', 'production_order', 31],
            4 => [PlanningException::Reschedule, 'Move out to Wk 52', 'stock_document', 41],
            5 => [PlanningException::Reschedule, 'Needed in Wk 51', 'purchase_order_line', 51],
        ], $messages);
        $this->assertSame([PlannedOrderType::Buy, PlannedOrderType::Buy, PlannedOrderType::Buy], array_column($plan['supply'], 'type'));
    }

    public function test_supply_needed_in_its_own_week_raises_no_message(): void
    {
        $plan = $this->plan(4, [new PlanningItem(id: 1, demand: $this->weekly(['0', '10']), receipts: [['date' => $this->week(1), 'qty' => '10', 'source_type' => 'production_order', 'source_id' => 1]])]);

        $this->assertSame([], $plan['supply']);
        $this->assertSame([], $plan['orders']);
    }

    /**
     * @param  list<PlanningItem>  $items
     * @return array<string, mixed>
     */
    private function plan(int $horizon, array $items): array
    {
        return (new PlanningEngine)->plan($this->today, $horizon, $items);
    }

    private function week(int $index): CarbonImmutable
    {
        return $this->today->startOfWeek()->addWeeks($index);
    }

    /**
     * @param  list<string>  $quantities
     * @return list<array{date: CarbonImmutable, qty: string}>
     */
    private function weekly(array $quantities): array
    {
        $rows = [];

        foreach ($quantities as $index => $qty) {
            if ($qty !== '0') {
                $rows[] = ['date' => $this->week($index)->addDays(2), 'qty' => $qty];
            }
        }

        return $rows;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<string>
     */
    private function column(array $plan, int $itemId, string $key): array
    {
        return array_map(fn (array $bucket): string => rtrim(rtrim($bucket[$key], '0'), '.'), $plan['buckets'][$itemId]);
    }
}
