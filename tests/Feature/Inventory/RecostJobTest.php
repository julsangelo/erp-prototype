<?php

namespace Tests\Feature\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\RecostMode;
use App\Inventory\Enums\RecostStatus;
use App\Inventory\PostingService;
use App\Inventory\Recost\RecostReplayer;
use App\Inventory\Recost\RecostService;
use App\Inventory\SubcontractorLocations;
use App\Inventory\Valuation\ReceiptRevaluationService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\RecostJob;
use App\Models\RecostJobItem;
use App\Models\RecostJobLine;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Manufacturing\ManufacturingTestHelpers;
use Tests\TestCase;

class RecostJobTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private User $accountant;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpManufacturing();
        $this->withoutVite();
        $this->features(off: [Feature::AdjustmentApproval]);
        $this->accountant = User::factory()->withRole('accountant')->create();
    }

    protected function postDocument(StockDocument $document, ?User $user = null, ?string $key = null): StockDocument
    {
        // These cases exercise manual preview creation. Keep their fixture postings out of RC-3's automatic queue.
        $settings = InventorySetting::current();
        $recostMode = $settings->recost_mode;
        $settings->recost_mode = RecostMode::Off;
        $settings->save();

        try {
            return app(PostingService::class)->post($document, $user ?? $this->clerk, $key ?? (string) Str::uuid());
        } finally {
            $settings->recost_mode = $recostMode;
            $settings->save();
        }
    }

    private function day(int $daysAgo): string
    {
        return CarbonImmutable::today()->subDays($daysAgo)->toDateString();
    }

    private function receiveOn(Item $item, string $qty, string $cost, string $date, ?User $user = null): StockDocument
    {
        return $this->postDocument($this->draft(DocumentType::Receipt, [[
            'item_id' => $item->id, 'qty' => $qty, 'uom_id' => $item->base_uom_id, 'to_location_id' => $this->stock->id, 'unit_cost' => $cost,
        ]], ['posting_date' => $date], $user), $user);
    }

    private function deliverOn(Item $item, string $qty, string $date): StockDocument
    {
        return $this->postDocument($this->draft(DocumentType::Delivery, [[
            'item_id' => $item->id, 'qty' => $qty, 'uom_id' => $item->base_uom_id, 'from_location_id' => $this->stock->id,
        ]], ['partner_name' => 'Customer A', 'posting_date' => $date]));
    }

    /** @param  list<int>  $itemIds */
    private function job(array $itemIds, string $from, ?User $user = null): RecostJob
    {
        $this->actingAs($user ?? $this->accountant)
            ->post(route('accounting.recost.store'), ['from_date' => $from, 'item_ids' => $itemIds])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        return RecostJob::query()->latest('id')->firstOrFail();
    }

    private function moveOf(StockDocument $document): StockMove
    {
        return StockMove::query()->where('document_id', $document->id)->orderBy('id')->firstOrFail();
    }

    /** @return list<array{int|null, string, string, string, string, bool, string}> [move, difference, debit, credit, entry date, frozen, new unit cost] */
    private function lines(RecostJob $job): array
    {
        return RecostJobLine::query()->where('job_id', $job->id)->orderBy('id')->get()
            ->map(fn (RecostJobLine $line): array => [$line->stock_move_id, $line->difference, $line->debit_account, $line->credit_account, $line->entry_date->toDateString(), $line->frozen, $line->new_unit_cost])
            ->all();
    }

    private function jobItem(RecostJob $job, Item $item): RecostJobItem
    {
        return RecostJobItem::query()->where('job_id', $job->id)->where('item_id', $item->id)->firstOrFail();
    }

    public function test_replaying_a_history_without_back_dated_moves_reproduces_the_posted_costs_exactly(): void
    {
        $this->features(on: [Feature::NegativeStock]);
        $item = Item::factory()->create();
        $bin = $this->secondLocation();

        $this->receiveOn($item, '30', '10.15', $this->day(30));
        $this->receiveOn($item, '7', '12.333', $this->day(29));
        $this->deliverOn($item, '11', $this->day(28));
        $this->postDocument($this->draft(DocumentType::Transfer, [['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id]], [
            'from_location_id' => $this->stock->id, 'to_location_id' => $bin->id, 'posting_date' => $this->day(27),
        ]));
        $this->postDocument($this->draft(DocumentType::Scrap, [['item_id' => $item->id, 'qty' => '3', 'uom_id' => $item->base_uom_id]], [
            'from_location_id' => $this->stock->id, 'posting_date' => $this->day(26),
        ]));
        $this->postDocument($this->draft(DocumentType::Adjustment, [
            ['item_id' => $item->id, 'qty' => '2', 'uom_id' => $item->base_uom_id, 'direction' => 'loss', 'from_location_id' => $this->stock->id],
        ], ['posting_date' => $this->day(25)]));
        $this->receiveOn($item, '13', '9.87', $this->day(24));
        $this->postDocument($this->draft(DocumentType::Transfer, [['item_id' => $item->id, 'qty' => '5', 'uom_id' => $item->base_uom_id]], [
            'from_location_id' => $bin->id, 'to_location_id' => $this->stock->id, 'posting_date' => $this->day(23),
        ]));
        $this->deliverOn($item, '34', $this->day(23)); // the last units take the remaining value
        $this->receiveOn($item, '5', '8.5', $this->day(22));
        $this->deliverOn($item, '9', $this->day(22)); // short: stock goes negative
        $this->receiveOn($item, '20', '11.11', $this->day(21)); // re-costs the short units (revaluation residual)
        $delivery = $this->deliverOn($item, '4', $this->day(20));
        $receipt = $this->receiveOn($item, '6', '13.07', $this->day(19));
        app(PostingService::class)->reverse($delivery, $this->clerk, (string) Str::uuid());
        app(PostingService::class)->reverse($receipt, $this->clerk, (string) Str::uuid());
        $this->deliverOn($item, '1', $this->day(0));

        $locationTypes = Location::query()->get()->mapWithKeys(fn (Location $location): array => [$location->id => $location->type])->all();
        $replay = app(RecostReplayer::class)->replay($item, $this->day(60), $locationTypes);
        $valuation = $this->valuation($item);

        $this->assertSame([], $replay->changes);
        $this->assertSame($valuation->qty_on_hand, $replay->qty);
        $this->assertSame($valuation->total_value, $replay->value);
        $this->assertSame($valuation->average_cost, $replay->average);

        // Starting from a posted opening gives the same replay as streaming the whole history.
        $replayer = app(RecostReplayer::class);
        $anchored = 0;

        foreach ([25, 22, 20, 19, 10, 0] as $daysAgo) {
            $opening = $replayer->opening($item, $this->day($daysAgo), $locationTypes, []);
            $anchored += $opening === null ? 0 : 1;
            $this->assertEquals($replayer->replay($item, $this->day($daysAgo), $locationTypes), $replayer->replay($item, $this->day($daysAgo), $locationTypes, [], $opening), "from {$this->day($daysAgo)}");
        }

        $this->assertGreaterThan(0, $anchored);

        $job = $this->job([$item->id], $this->day(30));
        $row = $this->jobItem($job, $item);

        $this->assertSame(RecostStatus::Preview, $job->status);
        $this->assertNull($row->skip_reason);
        $this->assertSame($row->old_value, $row->new_value);
        $this->assertSame($row->old_average, $row->new_average);
        $this->assertSame([], $this->lines($job));
        $this->assertSame('0.0000', $job->value_difference);
    }

    public function test_the_replay_starts_from_a_posted_opening_and_only_those_moves_count_against_the_cap(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(20));
        $this->deliverOn($item, '10', $this->day(15));
        $anchor = $this->deliverOn($item, '10', $this->day(12));
        $delivery = $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5)); // back-dated, after the opening

        $locationTypes = Location::query()->get()->mapWithKeys(fn (Location $location): array => [$location->id => $location->type])->all();
        $replayer = app(RecostReplayer::class);
        $opening = $replayer->opening($item, $this->day(6), $locationTypes, []);

        $this->assertNotNull($opening);
        $this->assertSame($this->moveOf($anchor)->id, $opening->afterMoveId);
        $this->assertSame(['80.0000', '800.0000', '10.000000'], [$opening->qty, $opening->total, $opening->average]);
        $this->assertSame(2, $replayer->moveCount($item, $opening));
        $this->assertEquals($replayer->replay($item, $this->day(6), $locationTypes), $replayer->replay($item, $this->day(6), $locationTypes, [], $opening));

        config(['inventory.recost.max_moves' => 2]);
        $job = $this->job([$item->id], $this->day(6));

        // 80 × 10 + 100 × 4 → average 6.666667; the delivery takes 333.3334 instead of 500.
        $this->assertSame(RecostStatus::Preview, $job->status);
        $this->assertSame([[$this->moveOf($delivery)->id, '-166.6666', '1150', '5100', $this->day(2), false, '6.666667']], $this->lines($job));
    }

    public function test_moves_before_the_from_date_posted_out_of_date_order_replay_as_posted(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '50', $this->day(5)); // 500
        $this->receiveOn($item, '100', '4', $this->day(7)); // back-dated before the from-date: posted average 6
        $this->deliverOn($item, '10', $this->day(3)); // 60
        $this->deliverOn($item, '10', $this->day(1)); // 60

        $locationTypes = Location::query()->get()->mapWithKeys(fn (Location $location): array => [$location->id => $location->type])->all();
        $replayer = app(RecostReplayer::class);
        $opening = $replayer->opening($item, $this->day(2), $locationTypes, []);
        $full = $replayer->replay($item, $this->day(2), $locationTypes);

        $this->assertNotNull($opening);
        $this->assertEquals($full, $replayer->replay($item, $this->day(2), $locationTypes, [], $opening));
        $this->assertSame(['780.0000', '6.000000', []], [$full->value, $full->average, $full->changes]);

        $job = $this->job([$item->id], $this->day(2));

        $this->assertSame([], $this->lines($job));
        $this->assertSame('0.0000', $job->value_difference);
    }

    public function test_a_reversed_recosted_issue_and_its_reversal_cancel_out(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-20'));
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $delivery = $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5));
        app(PostingService::class)->reverse($delivery, $this->clerk, (string) Str::uuid());

        $job = $this->job([$item->id], $this->day(5));
        $row = $this->jobItem($job, $item);

        $this->assertSame([], $this->lines($job));
        $this->assertSame('1400.0000', $row->old_value);
        $this->assertSame('1400.0000', $row->new_value);
        $this->assertSame('0.0000', $job->value_difference);
    }

    public function test_a_reversal_in_another_month_gets_the_offsetting_line(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-01-01'));
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $delivery = $this->deliverOn($item, '50', $this->day(2)); // 30 Dec
        $this->receiveOn($item, '100', '4', $this->day(5));
        $reversal = app(PostingService::class)->reverse($delivery, $this->clerk, (string) Str::uuid()); // 1 Jan

        $job = $this->job([$item->id], $this->day(5));

        $this->assertSame([
            [$this->moveOf($delivery)->id, '-150.0000', '1150', '5100', '2026-12-30', false, '7.000000'],
            [$this->moveOf($reversal)->id, '150.0000', '5100', '1150', '2027-01-01', false, '7.000000'],
        ], $this->lines($job));
        $this->assertSame('0.0000', $job->value_difference);
    }

    public function test_a_reversed_receipt_after_the_from_date_keeps_its_cost(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $receipt = $this->receiveOn($item, '20', '12', $this->day(3));
        $delivery = $this->deliverOn($item, '50', $this->day(2)); // posted at (1000 + 240) / 120 = 10.333333
        $this->receiveOn($item, '100', '4', $this->day(5));
        $reversal = app(PostingService::class)->reverse($receipt, $this->clerk, (string) Str::uuid());

        $job = $this->job([$item->id], $this->day(5));

        // By date: (1000 + 400 + 240) / 220 = 7.454545; 50 × 7.454545 = 372.7273 instead of 516.6667.
        $this->assertSame([[$this->moveOf($delivery)->id, '-143.9394', '1150', '5100', $this->day(2), false, '7.454545']], $this->lines($job));
        $this->assertDatabaseMissing('recost_job_lines', ['stock_move_id' => $this->moveOf($reversal)->id]);
        $this->assertSame('143.9394', $job->value_difference);
    }

    public function test_refresh_checks_the_horizon_again(): void
    {
        $item = Item::factory()->create();
        $job = $this->job([$item->id], $this->day(80));

        $this->travel(20)->days();

        $this->actingAs($this->accountant)->post(route('accounting.recost.refresh', $job))
            ->assertSessionHasErrors(['from_date' => 'The from-date can be at most 90 days back (on or after '.CarbonImmutable::today()->subDays(90)->format('d M Y').'). For an older correction, post a manual adjustment instead.']);
        $this->assertSame(RecostStatus::Preview, $job->fresh()?->status);
    }

    public function test_a_stored_horizon_outside_1_to_366_is_clamped(): void
    {
        DB::table('inventory_settings')->update(['recost_horizon_days' => 999]);

        $this->expectExceptionMessage('at most 366 days back');
        app(RecostService::class)->assertFromDate(CarbonImmutable::today()->subDays(400));
    }

    public function test_a_late_landed_cost_keeps_its_split_and_creates_no_line(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '40', $this->day(8));
        // Posted today but dated at the receipt: 60 % on hand raises the average, 40 % goes to COGS already.
        app(ReceiptRevaluationService::class)->post(
            [['stock_document_line_id' => (int) $receipt->lines()->value('id'), 'amount' => '77.77']],
            '2120', 'landed_cost', 1, CarbonImmutable::parse($this->day(10)), $this->accountant, (string) Str::uuid(),
        );
        $this->deliverOn($item, '10', $this->day(2));
        $this->receiveOn($item, '5', '9', $this->day(1));
        $this->deliverOn($item, '3', $this->day(0));

        $job = $this->job([$item->id], $this->day(10));
        $row = $this->jobItem($job, $item);

        $this->assertNull($row->skip_reason);
        $this->assertSame([], $this->lines($job));
        $this->assertSame($row->old_value, $row->new_value);
        $this->assertSame($row->old_average, $row->new_average);
    }

    public function test_an_opening_after_a_late_landed_cost_includes_its_on_hand_share(): void
    {
        $item = Item::factory()->create();
        $receipt = $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '40', $this->day(8));
        app(ReceiptRevaluationService::class)->post(
            [['stock_document_line_id' => (int) $receipt->lines()->value('id'), 'amount' => '77.77']],
            '2120', 'landed_cost', 1, CarbonImmutable::parse($this->day(10)), $this->accountant, (string) Str::uuid(),
        );
        $this->deliverOn($item, '10', $this->day(4));
        $this->deliverOn($item, '10', $this->day(2));
        $this->receiveOn($item, '30', '3', $this->day(3)); // back-dated, after the opening

        $locationTypes = Location::query()->get()->mapWithKeys(fn (Location $location): array => [$location->id => $location->type])->all();
        $replayer = app(RecostReplayer::class);
        $revaluations = $replayer->revaluations(Company::current()->id, [$item->id])[$item->id] ?? [];
        $opening = $replayer->opening($item, $this->day(3), $locationTypes, $revaluations);

        $this->assertCount(1, $revaluations);
        $this->assertNotNull($opening);
        $this->assertSame(['50.0000', '538.8850'], [$opening->qty, $opening->total]); // 600 + 60 % of 77.77 − 10 × 10.7777
        $this->assertEquals($replayer->replay($item, $this->day(3), $locationTypes, $revaluations), $replayer->replay($item, $this->day(3), $locationTypes, $revaluations, $opening));
    }

    public function test_a_back_dated_cheaper_receipt_recosts_a_later_customer_issue(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $delivery = $this->deliverOn($item, '50', $this->day(2)); // 50 × 10.00 = 500.00
        $this->receiveOn($item, '100', '4', $this->day(5), $this->accountant); // posted now, dated before the delivery

        $this->assertSame('6.000000', $this->valuation($item)->average_cost); // (50 × 10 + 400) / 150 as posted

        $job = $this->job([$item->id], $this->day(5));
        $row = $this->jobItem($job, $item);

        // Date order: 100 × 10 + 100 × 4 → average 7; the delivery takes 50 × 7 = 350 instead of 500.
        $this->assertStringStartsWith('RCJ-'.now()->year.'-', $job->number);
        $this->assertSame(RecostStatus::Preview, $job->status);
        $this->assertSame([[$this->moveOf($delivery)->id, '-150.0000', '1150', '5100', $this->day(2), false, '7.000000']], $this->lines($job));
        $this->assertSame('6.000000', $row->old_average);
        $this->assertSame('7.000000', $row->new_average);
        $this->assertSame('900.0000', $row->old_value);
        $this->assertSame('1050.0000', $row->new_value);
        $this->assertSame('150.0000', $job->value_difference);
        $this->assertSame(StockMove::query()->where('item_id', $item->id)->max('id'), $job->move_watermark);
    }

    public function test_a_cost_increase_swaps_debit_and_credit(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $delivery = $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '16', $this->day(5));

        $job = $this->job([$item->id], $this->day(5));

        $this->assertSame([[$this->moveOf($delivery)->id, '150.0000', '5100', '1150', $this->day(2), false, '13.000000']], $this->lines($job));
        $this->assertSame('-150.0000', $job->value_difference);
    }

    public function test_internal_transfers_and_subcontractor_moves_get_no_line(): void
    {
        $item = Item::factory()->create();
        $bin = $this->secondLocation();
        $subcontractor = app(SubcontractorLocations::class)->forSupplier(999, 'ACME', 'Acme Fillers');
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->postDocument($this->draft(DocumentType::Transfer, [['item_id' => $item->id, 'qty' => '30', 'uom_id' => $item->base_uom_id]], [
            'from_location_id' => $this->stock->id, 'to_location_id' => $bin->id, 'posting_date' => $this->day(3),
        ]));
        // Components sent to a subcontractor (the subcontract flow's transfer leg; it never touches the valuation).
        $send = $this->postedTransferMove($item, $this->stock, $subcontractor, '10', $this->day(3));
        $delivery = $this->deliverOn($item, '20', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5));

        $job = $this->job([$item->id], $this->day(5));
        $lines = $this->lines($job);

        $this->assertCount(1, $lines);
        $this->assertSame($this->moveOf($delivery)->id, $lines[0][0]);
        $this->assertSame('5100', $lines[0][3]);
        $this->assertDatabaseMissing('recost_job_lines', ['stock_move_id' => $send->id]);
    }

    public function test_an_issue_to_an_open_order_corrects_wip_and_to_a_closed_order_its_variance_account(): void
    {
        $rm = $this->item('RM-1');
        $fg = $this->item('FG-1', ItemClass::FinishedGood);
        $fgStandard = $this->item('FG-STD', ItemClass::FinishedGood);
        $fgStandard->update(['costing_method' => 'standard', 'standard_cost' => '100']);
        $this->bom($fg, '10', [[$rm, '20']]);
        $this->bom($fgStandard, '10', [[$rm, '20']]);
        $this->receiveOn($rm, '100', '10', $this->day(10));

        $orders = [];

        foreach ([$fg, $fg, $fgStandard] as $product) {
            $order = $this->orders()->release($this->order($product, '10'), $this->planner);
            $material = $order->materials()->where('item_id', $rm->id)->valueOrFail('id');
            $orders[] = $this->orders()->issue($order, $this->planner, [['material_id' => $material, 'qty' => '10']]);
        }

        [$open, $closed, $closedStandard] = $orders;
        ProductionOrder::query()->whereKey([$closed->id, $closedStandard->id])->update(['status' => ProductionOrderStatus::Closed]);
        $this->receiveOn($rm, '100', '4', $this->day(5)); // average by date 7: each issue of 10 drops from 100 to 70

        $job = $this->job([$rm->id], $this->day(5));
        $lines = RecostJobLine::query()->where('job_id', $job->id)->get()->keyBy('production_order_id');

        $this->assertCount(3, $lines);
        $this->assertSame(['1150', '1160', '-30.0000'], [$lines[$open->id]->debit_account, $lines[$open->id]->credit_account, $lines[$open->id]->difference]);
        $this->assertSame(['1150', '5185'], [$lines[$closed->id]->debit_account, $lines[$closed->id]->credit_account]);
        $this->assertSame(['1150', '5181'], [$lines[$closedStandard->id]->debit_account, $lines[$closedStandard->id]->credit_account]);

        $this->actingAs($this->accountant)->get(route('accounting.recost.show', $job))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('inventory/recost/show')
                ->where('lines', fn ($rows): bool => collect($rows)->contains(fn (array $row): bool => $row['what'] === "Issue to {$closed->number}" && $row['order_closed'] === true && str_starts_with($row['corrected_to'], '5185')))
                ->where('gl.debit', '90.00'));
    }

    public function test_a_standard_cost_item_is_skipped_with_a_reason(): void
    {
        $item = Item::factory()->create(['costing_method' => 'standard', 'standard_cost' => '10']);
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5));

        $job = $this->job([$item->id], $this->day(5));

        $this->assertSame(RecostService::STANDARD_SKIPPED, $this->jobItem($job, $item)->skip_reason);
        $this->assertSame([], $this->lines($job));
    }

    public function test_no_later_outbound_move_means_nothing_to_recost(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '20', $this->day(8));
        $this->receiveOn($item, '100', '4', $this->day(5));

        $job = $this->job([$item->id], $this->day(5));

        $this->assertSame(RecostStatus::Preview, $job->status);
        $this->assertSame('No later outbound moves; nothing to recost', $this->jobItem($job, $item)->skip_reason);
        $this->assertSame([], $this->lines($job));
        $this->actingAs($this->accountant)->get(route('accounting.recost.show', $job))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('items.0.nothing_to_recost', true));
    }

    public function test_lines_in_frozen_days_are_marked_and_dated_the_first_open_day(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $frozenIssue = $this->deliverOn($item, '20', $this->day(4));
        $openIssue = $this->deliverOn($item, '20', $this->day(2));
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = $this->day(3);
        $settings->save();
        $this->receiveOn($item, '100', '4', $this->day(5), $this->accountant); // back-dating into the freeze

        $job = $this->job([$item->id], $this->day(5));

        $this->assertSame([
            [$this->moveOf($frozenIssue)->id, '-60.0000', '1150', '5100', $this->day(2), true, '7.000000'],
            [$this->moveOf($openIssue)->id, '-60.0000', '1150', '5100', $this->day(2), false, '7.000000'],
        ], $this->lines($job));

        $catchUp = CarbonImmutable::parse($this->day(2))->format('d M Y');
        $this->actingAs($this->accountant)->get(route('accounting.recost.show', $job))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('lines.0.frozen', true)
                ->where('lines.0.entry_date', $catchUp)
                ->where('lines.1.frozen', false)
                ->where('catchUpDate', $catchUp));
    }

    public function test_the_from_date_is_limited_by_the_horizon_and_the_horizon_by_366_days(): void
    {
        $item = Item::factory()->create();

        $this->actingAs($this->accountant)
            ->post(route('accounting.recost.store'), ['from_date' => $this->day(91), 'item_ids' => [$item->id]])
            ->assertSessionHasErrors(['from_date' => 'The from-date can be at most 90 days back (on or after '.CarbonImmutable::parse($this->day(90))->format('d M Y').'). For an older correction, post a manual adjustment instead.']);
        $this->assertSame(0, RecostJob::query()->count());

        $admin = User::factory()->admin()->create();
        $settings = InventorySetting::current();
        $input = [...$settings->toSettingsArray(), 'features' => array_keys(array_filter($settings->featureMap()))];

        $this->actingAs($admin)->put(route('inventory.settings.update'), [...$input, 'recost_horizon_days' => 367])
            ->assertSessionHasErrors(['recost_horizon_days' => 'The recost horizon must be between 1 and 366 days.']);
        $this->actingAs($admin)->put(route('inventory.settings.update'), [...$input, 'recost_horizon_days' => 0])
            ->assertSessionHasErrors('recost_horizon_days');
        $this->actingAs($admin)->put(route('inventory.settings.update'), [...$input, 'recost_horizon_days' => 366, 'recost_mode' => 'off'])
            ->assertSessionHasNoErrors();

        $settings->refresh();
        $this->assertSame(366, $settings->recost_horizon_days);
        $this->assertSame('off', $settings->recost_mode->value);

        $this->job([$item->id], $this->day(200));
        $this->assertSame(1, RecostJob::query()->count());
    }

    public function test_new_settings_default_to_queue_and_a_90_day_horizon(): void
    {
        $settings = InventorySetting::current();

        $this->assertSame('queue', $settings->recost_mode->value);
        $this->assertSame(90, $settings->recost_horizon_days);
    }

    public function test_too_many_moves_or_items_fail_the_job_with_a_plain_message(): void
    {
        $item = Item::factory()->create();
        $other = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '10', $this->day(4));
        $this->deliverOn($item, '10', $this->day(3));
        $this->receiveOn($item, '100', '4', $this->day(5));

        config(['inventory.recost.max_moves' => 2]);
        $job = $this->job([$item->id], $this->day(5));

        $this->assertSame(RecostStatus::Failed, $job->status);
        $this->assertSame('Too many moves after the from-date. Split the job.', $job->failure_message);
        $this->assertSame([], $this->lines($job));
        $this->assertTrue($this->jobItem($job, $item)->open);

        config(['inventory.recost.max_moves' => null, 'inventory.recost.max_items' => 1]);
        $second = $this->job([$other->id, Item::factory()->create()->id], $this->day(5));

        $this->assertSame(RecostStatus::Failed, $second->status);
        $this->assertSame('Too many items: at most 1 per job. Split the job.', $second->failure_message);

        // A refresh within the limits builds the preview.
        config(['inventory.recost.max_items' => null]);
        $this->actingAs($this->accountant)->post(route('accounting.recost.refresh', $job))->assertSessionHasNoErrors();
        $this->assertSame(RecostStatus::Preview, $job->fresh()?->status);
        $this->assertNull($job->fresh()?->failure_message);
    }

    public function test_an_item_has_one_open_job_until_the_job_is_discarded(): void
    {
        $item = Item::factory()->create();
        $first = $this->job([$item->id], $this->day(5));

        $this->actingAs($this->accountant)
            ->post(route('accounting.recost.store'), ['from_date' => $this->day(4), 'item_ids' => [$item->id]])
            ->assertSessionHasErrors(['item_ids' => "{$item->sku} already has an open recost job ({$first->number}). Refresh or discard that job first."]);

        try {
            RecostJobItem::query()->create(['job_id' => $first->id, 'item_id' => Item::factory()->create()->id, 'from_date' => $this->day(5), 'open' => true, 'open_item_key' => $item->id]);
            $this->fail('The unique index on open_item_key did not hold.');
        } catch (UniqueConstraintViolationException) {
            // Expected: one open job item per item.
        }

        $this->actingAs($this->accountant)->post(route('accounting.recost.discard', $first), ['reason' => ''])
            ->assertSessionHasErrors(['reason' => 'Enter a reason for discarding the job.']);
        $this->actingAs($this->accountant)->post(route('accounting.recost.discard', $first), ['reason' => 'Wrong from-date'])
            ->assertSessionHasNoErrors();

        $first->refresh();
        $row = $this->jobItem($first, $item);
        $this->assertSame(RecostStatus::Cancelled, $first->status);
        $this->assertSame('Wrong from-date', $first->cancel_reason);
        $this->assertFalse($row->open);
        $this->assertNull($row->open_item_key);

        $this->actingAs($this->accountant)->post(route('accounting.recost.refresh', $first))
            ->assertSessionHasErrors(['job' => "{$first->number} is cancelled and cannot be refreshed."]);

        $second = $this->job([$item->id], $this->day(4));
        $this->assertNotSame($first->id, $second->id);
        $this->assertTrue($this->jobItem($second, $item)->open);
    }

    public function test_refresh_rebuilds_the_lines_and_the_watermark(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5));
        $job = $this->job([$item->id], $this->day(5));
        $watermark = $job->move_watermark;

        $later = $this->deliverOn($item, '10', $this->day(1));
        $this->actingAs($this->accountant)->post(route('accounting.recost.refresh', $job))->assertSessionHasNoErrors()->assertRedirectToRoute('accounting.recost.show', $job);

        $job->refresh();
        $this->assertNotSame($watermark, $job->move_watermark);
        $this->assertSame($this->moveOf($later)->id, $job->move_watermark);
        $this->assertCount(2, $this->lines($job));
    }

    public function test_costs_are_masked_without_the_costs_key(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5));
        $job = $this->job([$item->id], $this->day(5));
        $runner = $this->userWith(['inventory.recost.run']);

        $this->actingAs($runner)->get(route('accounting.recost.show', $job))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('job.value_difference', null)
                ->where('items.0.old_value', null)
                ->where('items.0.new_average', null)
                ->where('lines.0.difference', null)
                ->where('lines.0.new_unit_cost', null)
                ->where('lines.0.corrected_to', '5100 Cost of goods sold')
                ->where('gl.debit', null)
                ->where('gl.rows.0.debit', null));
        $this->actingAs($runner)->get(route('accounting.recost.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('jobs.data.0.value_difference', null));

        $this->actingAs($this->accountant)->get(route('accounting.recost.show', $job))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('job.value_difference', '+150.00')
                ->where('items.0.new_average', '7.0000')
                ->where('lines.0.difference', '-150.00')
                ->where('gl.debit', '150.00'));
        $this->actingAs($this->accountant)->get(route('accounting.recost.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->component('inventory/recost/index')->where('jobs.data.0.value_difference', '+150.00'));
    }

    public function test_permissions(): void
    {
        $item = Item::factory()->create();
        $job = $this->job([$item->id], $this->day(5));
        $nobody = $this->userWith(['inventory.items.view', 'inventory.reports.view']);
        $viewer = $this->userWith(['inventory.costs.view']);
        $runner = $this->userWith(['inventory.recost.run']);

        $this->actingAs($nobody)->get(route('accounting.recost.index'))->assertForbidden();
        $this->actingAs($nobody)->get(route('accounting.recost.show', $job))->assertForbidden();

        $this->actingAs($viewer)->get(route('accounting.recost.index'))->assertOk();
        $this->actingAs($viewer)->get(route('accounting.recost.show', $job))->assertOk();
        $this->actingAs($viewer)->get(route('accounting.recost.create'))->assertForbidden();
        $this->actingAs($viewer)->post(route('accounting.recost.store'), ['from_date' => $this->day(1), 'item_ids' => [$item->id]])->assertForbidden();
        $this->actingAs($viewer)->post(route('accounting.recost.refresh', $job))->assertForbidden();
        $this->actingAs($viewer)->post(route('accounting.recost.discard', $job), ['reason' => 'x'])->assertForbidden();

        $this->actingAs($runner)->get(route('accounting.recost.index'))->assertOk();
        $this->actingAs($runner)->get(route('accounting.recost.create'))->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('inventory/recost/create')->where('horizonDays', 90));
        $this->actingAs($runner)->post(route('accounting.recost.refresh', $job))->assertRedirectToRoute('accounting.recost.show', $job);

        $this->assertTrue(User::factory()->withRole('inventory_manager')->create()->hasPermission('inventory.recost.run'));
        $this->assertTrue(User::factory()->admin()->create()->hasPermission('inventory.recost.run'));
        $this->assertFalse($this->clerk->hasPermission('inventory.recost.run'));
    }

    public function test_the_menu_shows_when_the_setting_is_on_or_a_job_exists(): void
    {
        $settings = InventorySetting::current();
        $settings->recost_mode = RecostMode::Off;
        $settings->save();

        $this->actingAs($this->accountant)->get(route('accounting.recost.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recostMenu', false)->where('settingOn', false));

        $this->job([Item::factory()->create()->id], $this->day(1));

        $this->actingAs($this->accountant)->get(route('accounting.recost.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('recostMenu', true));
    }

    public function test_the_menu_flag_reads_the_setting_without_creating_it(): void
    {
        InventorySetting::query()->delete();

        $this->assertTrue(RecostJob::menuVisible());
        $this->assertSame(0, InventorySetting::query()->count());
    }

    public function test_the_log_filters_by_search_and_trigger(): void
    {
        $first = Item::factory()->create(['sku' => 'RC-ALPHA']);
        $second = Item::factory()->create(['sku' => 'RC-BETA']);
        $this->receiveOn($first, '10', '10', $this->day(10));
        $delivery = $this->deliverOn($first, '5', $this->day(2));
        $this->receiveOn($first, '10', '4', $this->day(5));
        $a = $this->job([$first->id], $this->day(5));
        $b = $this->job([$second->id], $this->day(5));
        $numbers = fn (array $query): array => collect($this->actingAs($this->accountant)->get(route('accounting.recost.index', $query))->assertOk()->inertiaProps('jobs.data'))->pluck('number')->all();

        $this->assertSame([$b->number], $numbers(['search' => 'BETA']));
        $this->assertSame([$a->number], $numbers(['search' => $delivery->number]));
        $this->assertSame([$a->number], $numbers(['search' => $a->number]));
        $this->assertSame([$b->number, $a->number], $numbers(['trigger' => 'manual']));
        $this->assertSame([], $numbers(['trigger' => 'backdate']));
    }

    public function test_a_preview_writes_no_journal_valuation_balance_or_layer_rows(): void
    {
        $item = Item::factory()->create();
        $this->receiveOn($item, '100', '10', $this->day(10));
        $this->deliverOn($item, '50', $this->day(2));
        $this->receiveOn($item, '100', '4', $this->day(5));
        $tables = ['inventory_journal_entries', 'purchase_journal_entries', 'gl_journals', 'item_valuations', 'stock_balances', 'cost_layers', 'stock_moves', 'production_order_variances'];
        $snapshot = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all(), array_combine($tables, $tables));
        $before = $snapshot();
        $itemBefore = $item->fresh()?->toArray();

        $job = $this->job([$item->id], $this->day(5));
        $this->actingAs($this->accountant)->post(route('accounting.recost.refresh', $job))->assertSessionHasNoErrors();
        $this->actingAs($this->accountant)->post(route('accounting.recost.discard', $job), ['reason' => 'Checked the maths'])->assertSessionHasNoErrors();

        $this->assertCount(1, RecostJobLine::query()->where('job_id', $job->id)->get());
        $this->assertEquals($before, $snapshot());
        $this->assertEquals($itemBefore, $item->fresh()?->toArray());
    }

    /** A posted transfer move between two stock-holding locations, written the way PostingService writes one. */
    private function postedTransferMove(Item $item, Location $from, Location $to, string $qty, string $date): StockMove
    {
        $document = new StockDocument(['doc_type' => DocumentType::Transfer, 'posting_date' => $date, 'from_location_id' => $from->id, 'to_location_id' => $to->id]);
        $document->company_id = Company::current()->id;
        $document->number = 'TR-TEST-'.Str::random(6);
        $document->status = DocumentStatus::Posted;
        $document->save();
        $average = $this->valuation($item)->average_cost;

        return StockMove::query()->create([
            'company_id' => $document->company_id,
            'item_id' => $item->id,
            'from_location_id' => $from->id,
            'to_location_id' => $to->id,
            'qty_base' => $qty,
            'unit_cost' => $average,
            'total_cost' => (string) BigDecimal::of($qty)->multipliedBy($average)->toScale(4, RoundingMode::HalfUp),
            'posted_at' => $date,
            'document_id' => $document->id,
        ]);
    }
}
