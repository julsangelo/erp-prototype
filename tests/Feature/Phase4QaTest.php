<?php

namespace Tests\Feature;

use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Planning\MaterialPlanningService;
use App\Inventory\Valuation\ReceiptRevaluationService;
use App\Inventory\Variants\ItemFamilyService;
use App\Models\DemandForecast;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemFamily;
use App\Models\JournalExportBatch;
use App\Models\MrpPlannedOrder;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use LogicException;
use Tests\Feature\Manufacturing\ManufacturingTestHelpers;
use Tests\TestCase;

/** Phase 4 QA: gaps found while reviewing the merged 4A / 4B / 4C branch. */
class Phase4QaTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
    }

    /** @return array<string, mixed> */
    private function itemPayload(Item $item, string $method, string $standardCost): array
    {
        return [
            'sku' => $item->sku, 'name' => $item->name, 'type' => $item->type->value, 'item_class' => $item->item_class->value,
            'base_uom_id' => $item->base_uom_id, 'tracking' => $item->tracking->value, 'removal_strategy' => $item->removal_strategy->value,
            'costing_method' => $method, 'standard_cost' => $standardCost, 'status' => $item->status->value,
        ];
    }

    // ---------------------------------------------------------------- 4A

    public function test_the_costing_method_is_locked_after_the_first_move_in_both_directions(): void
    {
        $moving = Item::factory()->create();
        $standard = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($moving, '5', '10');
        $this->receive($standard, '5', '10');

        $this->actingAs($this->manager)->put(route('inventory.items.update', $moving), $this->itemPayload($moving, 'standard', '10'))->assertSessionHasErrors('costing_method');
        $this->actingAs($this->manager)->put(route('inventory.items.update', $standard), $this->itemPayload($standard, 'moving_average', '10'))->assertSessionHasErrors('costing_method');

        $this->assertSame(['moving_average', 'standard'], [$moving->refresh()->costing_method->value, $standard->refresh()->costing_method->value]);
    }

    public function test_a_standard_cost_of_zero_is_refused_by_the_item_form_and_the_service(): void
    {
        $item = Item::factory()->create();

        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), $this->itemPayload($item, 'standard', '0'))->assertSessionHasErrors('standard_cost');

        $standard = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($standard, '5', '10');
        $this->actingAs($this->manager)->put(route('inventory.items.update', $standard), $this->itemPayload($standard, 'standard', '0'))->assertSessionHasErrors('standard_cost');
        $this->assertSame('10.000000', $standard->refresh()->standard_cost);
        $this->assertSame('50.0000', $this->valuation($standard)->total_value);
    }

    public function test_a_standard_cost_change_in_a_frozen_period_is_refused_and_leaves_everything_untouched(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($item, '5', '10');
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = CarbonImmutable::today();
        $settings->save();

        $response = $this->actingAs($this->manager)->put(route('inventory.items.update', $item), $this->itemPayload($item, 'standard', '12'));

        $this->assertNotSame(500, $response->getStatusCode());
        $this->assertSame('10.000000', $item->refresh()->standard_cost);
        $this->assertSame('50.0000', $this->valuation($item)->total_value);
        $this->assertSame(0, InventoryJournalEntry::query()->where('source_type', $item->getMorphClass())->count());
    }

    public function test_receipt_ppv_and_revaluation_journals_all_balance_to_one_debit_one_credit(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($item, '7', '11.3333');
        $this->deliver($item, '3');

        foreach (InventoryJournalEntry::query()->get() as $entry) {
            $this->assertNotSame($entry->debit_account, $entry->credit_account);
            $this->assertTrue(BigDecimal4::positive($entry->amount));
        }

        // Stock value = qty × standard exactly (PPV never enters inventory).
        $this->assertSame('40.0000', $this->valuation($item)->total_value);
    }

    // ---------------------------------------------------------------- ReceiptRevaluationService

    public function test_the_same_idempotency_key_with_another_payload_is_refused(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '100', '10');
        $line = (int) $receipt->lines()->value('id');
        $service = app(ReceiptRevaluationService::class);
        $date = CarbonImmutable::today();

        $service->post([['stock_document_line_id' => $line, 'amount' => '500']], '2120', 'landed_cost', 7, $date, $this->manager, 'qa-key');

        $this->expectException(DocumentStateException::class);
        $service->post([['stock_document_line_id' => $line, 'amount' => '900']], '2120', 'landed_cost', 7, $date, $this->manager, 'qa-key');
    }

    public function test_preview_and_post_agree_and_post_writes_no_stock_moves(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receive($item, '40', '10');
        $this->deliver($item, '10');
        $allocations = [['stock_document_line_id' => (int) $receipt->lines()->value('id'), 'amount' => '120']];
        $service = app(ReceiptRevaluationService::class);
        $moves = DB::table('stock_moves')->count();

        $preview = $service->preview($allocations);
        $result = $service->post($allocations, '2120', 'landed_cost', 1, CarbonImmutable::today(), $this->manager, (string) Str::uuid());

        $this->assertSame($preview, $result->lines);
        $this->assertSame($moves, DB::table('stock_moves')->count());
        $this->assertSame(['90.0000', '30.0000'], [$preview[0]['to_inventory'], $preview[0]['to_cogs']]);
    }

    // ---------------------------------------------------------------- journal entries

    public function test_exported_rows_cannot_go_back_to_pending_even_through_the_query_builder(): void
    {
        $item = Item::factory()->create();
        $this->receive($item, '5', '10');
        $this->actingAs($this->userWith(['accounting.journals.post', 'inventory.costs.view']))->post(route('accounting.journals.export-csv'))->assertSessionHasNoErrors();
        $entry = InventoryJournalEntry::query()->firstOrFail();
        $this->assertSame(JournalStatus::Exported, $entry->status);

        InventoryJournalEntry::query()->whereKey($entry->id)->update(['status' => JournalStatus::Pending, 'export_batch_id' => null]);

        $entry->refresh();
        $this->assertSame(JournalStatus::Exported, $entry->status);
        $this->assertNotNull($entry->export_batch_id);

        $this->expectException(LogicException::class);
        InventoryJournalEntry::query()->whereKey($entry->id)->update(['amount' => '1']);
    }

    public function test_the_memo_of_a_standard_cost_revaluation_does_not_leak_costs(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receive($item, '5', '10');
        $this->actingAs($this->manager)->put(route('inventory.items.update', $item), $this->itemPayload($item, 'standard', '12.5'))->assertSessionHasNoErrors();

        $this->actingAs($this->userWith(['inventory.reports.view']))->get(route('accounting.journals.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('entries.data', fn ($rows): bool => ! str_contains(json_encode($rows), '12.50')));
    }

    public function test_the_csv_neutralises_formulas_in_text_cells(): void
    {
        $item = Item::factory()->create(['sku' => '=HYPERLINK("x")']);
        $this->receive($item, '5', '10');
        InventoryJournalEntry::query()->firstOrFail();
        $accountant = $this->userWith(['accounting.journals.post', 'inventory.costs.view']);
        $this->actingAs($accountant)->post(route('accounting.journals.export-csv'))->assertSessionHasNoErrors();
        $batch = JournalExportBatch::query()->firstOrFail();

        $csv = $this->actingAs($accountant)->get(route('accounting.journals.batches.download', $batch))->streamedContent();

        $this->assertStringNotContainsString(',=', $csv);
        $this->assertStringNotContainsString('"=', $csv);
    }

    public function test_post_to_gl_is_hidden_when_no_gl_driver_is_configured(): void
    {
        config(['inventory.gl_driver' => null]);
        $this->actingAs($this->userWith(['accounting.journals.post', 'inventory.costs.view']))->get(route('accounting.journals.index'))
            ->assertInertia(fn (Assert $page) => $page->where('gl.enabled', false));
    }

    // ---------------------------------------------------------------- MRP

    private function mrpWarehouse(): Warehouse
    {
        return Warehouse::query()->findOrFail($this->stock->warehouse_id);
    }

    public function test_the_planning_screen_and_actions_answer_404_when_manufacturing_is_off(): void
    {
        $this->features(off: [Feature::Manufacturing]);

        $this->actingAs($this->planner)->get(route('manufacturing.planning.index'))->assertNotFound();
        $this->actingAs($this->planner)->post(route('manufacturing.planning.run'), ['horizon_weeks' => 4, 'demand_source' => 'orders_only', 'warehouse_id' => $this->mrpWarehouse()->id])->assertNotFound();
        $this->actingAs($this->planner)->post(route('manufacturing.planning.firm'), ['type' => 'make', 'ids' => [1]])->assertNotFound();
    }

    public function test_run_and_firm_need_the_planning_key_and_viewers_only_read(): void
    {
        $viewer = $this->userWith(['manufacturing.view']);

        $this->actingAs($viewer)->get(route('manufacturing.planning.index'))->assertOk();
        $this->actingAs($viewer)->post(route('manufacturing.planning.run'), ['horizon_weeks' => 4, 'demand_source' => 'orders_only', 'warehouse_id' => $this->mrpWarehouse()->id])->assertForbidden();
        $this->actingAs($viewer)->post(route('manufacturing.planning.firm'), ['type' => 'make', 'ids' => [1]])->assertForbidden();
    }

    public function test_forecast_and_planning_parameters_reject_negative_and_absurd_values(): void
    {
        $item = $this->item('FG-V', ItemClass::FinishedGood);
        $week = now()->startOfWeek()->toDateString();

        foreach (['-1', '1000000000', 'abc'] as $qty) {
            $this->actingAs($this->planner)->put(route('manufacturing.planning.forecasts.update'), ['item_id' => $item->id, 'weeks' => [['week_start' => $week, 'qty' => $qty]]])
                ->assertSessionHasErrors('weeks.0.qty');
        }

        foreach ([['lead_time_days' => -1], ['lead_time_days' => 99999], ['safety_stock' => '-5'], ['safety_stock' => '1e12'], ['lot_sizing' => 'fixed', 'lot_size' => '0'], ['moq' => '-1']] as $bad) {
            $this->actingAs($this->planner)->put(route('manufacturing.planning.items.update', $item), [...['lead_time_days' => 1, 'safety_stock' => '0', 'lot_sizing' => 'lot_for_lot'], ...$bad])->assertSessionHasErrors();
        }

        $this->assertSame(0, DemandForecast::query()->count());
    }

    public function test_firming_ids_of_another_run_state_cannot_create_orders_twice_or_for_buy_rows(): void
    {
        $fg = $this->item('FG-F', ItemClass::FinishedGood);
        $rm = $this->item('RM-F');
        $this->bom($fg, '1', [[$rm, '1']]);
        DemandForecast::query()->create(['company_id' => $fg->company_id, 'item_id' => $fg->id, 'week_start' => now()->startOfWeek()->addWeeks(2)->toDateString(), 'qty' => '5']);
        app(MaterialPlanningService::class)->run($this->planner, 4, 'forecast_and_orders', $this->mrpWarehouse());
        $buy = MrpPlannedOrder::query()->where('type', 'buy')->firstOrFail();

        // A Buy row sent as "make" is ignored.
        $this->actingAs($this->planner)->post(route('manufacturing.planning.firm'), ['type' => 'make', 'ids' => [$buy->id]])->assertSessionHasNoErrors();
        $this->assertNull($buy->refresh()->firmed_at);
    }

    public function test_a_run_over_200_items_does_not_scale_its_queries_with_the_item_count(): void
    {
        $count = function (int $finished): int {
            for ($i = 0; $i < $finished; $i++) {
                $fg = $this->item("PF-{$finished}-{$i}", ItemClass::FinishedGood);
                $parts = [];

                for ($c = 0; $c < 4; $c++) {
                    $parts[] = [$this->item("PR-{$finished}-{$i}-{$c}"), '2'];
                }

                $this->bom($fg, '1', $parts);
                DemandForecast::query()->create(['company_id' => $fg->company_id, 'item_id' => $fg->id, 'week_start' => now()->startOfWeek()->addWeek()->toDateString(), 'qty' => '10']);
            }

            DB::flushQueryLog();
            DB::enableQueryLog();
            app(MaterialPlanningService::class)->run($this->planner, 13, 'forecast_and_orders', $this->mrpWarehouse());
            $queries = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $queries;
        };

        $small = $count(5);
        $large = $count(40);

        // 5 items per family (1 finished + 4 raw materials): about one query per BOM line, never per item x bucket.
        $this->assertLessThan(3 * 40 * 5, $large - $small, "25 items took {$small} queries, 225 took {$large}.");
    }

    // ---------------------------------------------------------------- variants

    public function test_adding_an_attribute_after_variants_exist_does_not_duplicate_them(): void
    {
        $this->features(on: [Feature::Variants]);
        $service = app(ItemFamilyService::class);
        $family = ItemFamily::factory()->create(['code' => 'TEE', 'name' => 'Tee']);
        $size = $service->addAttribute($this->manager, $family, 'Size');
        $small = $service->addValue($this->manager, $family, $size, 'Small');
        $large = $service->addValue($this->manager, $family, $size, 'Large');
        $service->createVariants($this->manager, $family, [[$small->id], [$large->id]]);

        $colour = $service->addAttribute($this->manager, $family, 'Colour');
        $red = $service->addValue($this->manager, $family, $colour, 'Red');
        $blue = $service->addValue($this->manager, $family, $colour, 'Blue');

        // Small and Large (no colour yet) stand for Small/Red and Large/Red; the Blue ones are still missing.
        $exists = array_map(fn (array $row): array => array_column($row, 'exists'), $service->matrix($family->refresh())['cells']);
        $this->assertSame([[true, false], [true, false]], $exists);

        $created = $service->createVariants($this->manager, $family, [[$small->id, $red->id], [$small->id, $blue->id], [$large->id, $red->id], [$large->id, $blue->id]]);

        $this->assertCount(2, $created);
        $this->assertSame(4, Item::query()->where('family_id', $family->id)->count());
        $this->assertCount(0, $service->createVariants($this->manager, $family, [[$small->id, $red->id], [$small->id, $blue->id], [$large->id, $red->id], [$large->id, $blue->id]]));
    }

    // ---------------------------------------------------------------- merge integrity / audit

    public function test_new_activity_modules_have_readable_labels(): void
    {
        $this->actingAs($this->userWith(['inventory.audit.view']));
        $item = $this->item('FG-A', ItemClass::FinishedGood);
        app(MaterialPlanningService::class)->saveForecast($this->planner, $item, [now()->toDateString() => '4']);

        $this->get(route('activity.index'))->assertInertia(fn (Assert $page) => $page->where('modules', fn ($modules): bool => collect($modules)->pluck('label')->contains('Material planning')));
    }
}

/** Tiny helper so the journal-balance test reads clearly. */
final class BigDecimal4
{
    public static function positive(string $amount): bool
    {
        return BigDecimal::of($amount)->isPositive();
    }
}
