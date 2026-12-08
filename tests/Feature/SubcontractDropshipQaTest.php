<?php

namespace Tests\Feature;

use App\Inventory\DocumentService;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\PostingService;
use App\Inventory\SubcontractorLocations;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\ManufacturingException;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\PostingRequest;
use App\Models\ProductionOrder;
use App\Models\ReasonCode;
use App\Models\ReorderRule;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Database\Factories\ItemFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\AssertionFailedError;
use Tests\Feature\Manufacturing\ManufacturingTestHelpers;
use Tests\TestCase;

/**
 * Senior QA pass over the drop-ship and subcontracting hooks: leaks of subcontractor stock into "available",
 * boundary quantities, atomicity, idempotency, the frozen date and the books (WIP reconciles to zero).
 */
class SubcontractDropshipQaTest extends TestCase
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

        if (! Schema::hasColumn('stock_document_lines', 'purchase_order_line_id')) {
            Schema::table('stock_document_lines', function (Blueprint $table): void {
                $table->unsignedBigInteger('purchase_order_line_id')->nullable();
            });
        }

        $this->setUpManufacturing();
        $this->sub = app(SubcontractorLocations::class)->forSupplier(501, 'acme', 'Acme Sewing');
        $this->fg = $this->item('FG-1', ItemClass::FinishedGood);
        $this->rm1 = $this->item('RM-1');
        $this->rm2 = $this->item('RM-2', ItemClass::RawMaterial, 'kg');
        $this->bom($this->fg, '1', [[$this->rm1, '2'], [$this->rm2, '1', '10']]);
        $this->receive($this->rm1, '100', '10');
        $this->receive($this->rm2, '50', '4');
    }

    // ================================================================== drop-ship

    public function test_dropship_refuses_zero_and_negative_quantities(): void
    {
        $item = Item::factory()->create();

        foreach (['0', '-2'] as $qty) {
            try {
                $this->dropship($item, $qty, '5');
                $this->fail("A drop-ship line with quantity {$qty} was accepted.");
            } catch (StockRuleException|UomConversionException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_a_customer_return_without_any_delivery_is_allowed_and_books_grni_against_clearing(): void
    {
        $item = Item::factory()->create();

        $return = $this->postDocument($this->dropship($item, '2', '10', 'return'));

        $entry = InventoryJournalEntry::query()->where('stock_document_id', $return->id)->sole();
        $this->assertSame(['2110', '2115', '20.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $this->assertSame(0, StockBalance::query()->where('item_id', $item->id)->count());
    }

    public function test_dropship_journals_balance_events_fire_once_and_a_replay_stays_silent(): void
    {
        $item = Item::factory()->create();
        $fired = 0;
        Event::listen(StockDocumentPosted::class, function () use (&$fired): void {
            $fired++;
        });
        $draft = $this->dropship($item, '3', '7.5');

        $first = $this->postDocument($draft, null, 'ds-once');
        $replay = $this->postDocument($draft, null, 'ds-once');
        $reversal = app(PostingService::class)->reverse($first, $this->manager, 'ds-once-rev');

        $this->assertSame($first->id, $replay->id);
        $this->assertSame(1, $fired);
        $this->assertSame(0, StockBalance::query()->where('item_id', $item->id)->count());
        $this->assertNull(StockMove::query()->where('document_id', $first->id)->value('lot_id'));

        foreach ([$first, $reversal] as $document) {
            $entries = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->get();
            $this->assertCount(1, $entries);
            $this->assertNotSame($entries->first()->debit_account, $entries->first()->credit_account);
        }

        // Delivery + reversal net to zero on both accounts.
        $net = fn (string $account): string => (string) BigDecimal::of('0')
            ->plus(InventoryJournalEntry::query()->where('debit_account', $account)->whereIn('stock_document_id', [$first->id, $reversal->id])->sum('amount'))
            ->minus(InventoryJournalEntry::query()->where('credit_account', $account)->whereIn('stock_document_id', [$first->id, $reversal->id])->sum('amount'))
            ->strippedOfTrailingZeros();
        $this->assertSame('0', $net('2115'));
        $this->assertSame('0', $net('2110'));
    }

    public function test_dropship_costs_are_hidden_from_users_without_the_cost_permission(): void
    {
        $item = Item::factory()->create();
        $document = $this->postDocument($this->dropship($item, '3', '123.4567'));

        $this->actingAs($this->clerk)->get(route('inventory.documents.show', $document))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('document.lines.0.unit_cost', null)
                ->where('document.lines.0.amount', null)
                ->where('document.total', null)
                ->where('journalPreview', null));
        $this->actingAs($this->clerk)->get(route('inventory.documents.show', $document))->assertDontSee('123.4567')->assertDontSee('370.37');
        $this->actingAs($this->clerk)->get(route('inventory.movements.index'))->assertOk()->assertDontSee('123.4567');
    }

    // ================================================================== subcontract: leaks

    public function test_the_below_reorder_kpi_ignores_stock_at_the_subcontractor(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20']]);
        ReorderRule::query()->create(['company_id' => Company::current()->id, 'item_id' => $this->rm1->id, 'warehouse_id' => $this->stock->warehouse_id, 'min_qty' => '90', 'max_qty' => '200', 'multiple' => '1']);

        $this->actingAs($this->manager)->get(route('inventory.overview'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('kpis.below_reorder_count', 1)
                ->where('belowReorder.0.on_hand', '80'));
    }

    public function test_a_lot_that_exists_only_at_the_subcontractor_is_not_offered_on_the_document_screen(): void
    {
        $this->features(on: [Feature::Lots]);
        $lotComponent = Item::factory()->lotTracked()->create(['sku' => 'RM-LOT', 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->receive($lotComponent, '10', '3', lotNo: 'L-1');
        $fg2 = $this->item('FG-2', ItemClass::FinishedGood);
        $this->bom($fg2, '1', [[$lotComponent, '1']]);
        $order = $this->orders()->createSubcontract($this->planner, $this->data($fg2, '10'));
        $this->send($order, [[$lotComponent, '10']]);

        $this->actingAs($this->manager)->get(route('inventory.documents.create'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page->where('options.lots', fn ($lots): bool => collect($lots)->doesntContain('lot_no', 'L-1')));
    }

    public function test_a_clerk_cannot_pick_the_subcontractor_location_through_http(): void
    {
        $line = ['item_id' => $this->rm1->id, 'qty' => '1', 'uom_id' => $this->rm1->base_uom_id];

        foreach ([
            ['from_location_id' => $this->stock->id, 'to_location_id' => $this->sub->id],
            ['from_location_id' => $this->sub->id, 'to_location_id' => $this->stock->id],
        ] as $locations) {
            $this->actingAs($this->clerk)->post(route('inventory.documents.store'), [
                'doc_type' => 'transfer',
                'posting_date' => now()->toDateString(),
                ...$locations,
                'lines' => [[...$line, ...$locations]],
            ])->assertSessionHasErrors();
        }

        $this->assertSame(0, StockDocument::query()->where('doc_type', DocumentType::Transfer)->count());
    }

    // ================================================================== subcontract: quantities

    public function test_sending_cannot_take_stock_reserved_for_another_order(): void
    {
        $first = $this->subcontract('45');   // reserves 90 of the 100 RM-1
        $second = $this->subcontract('5');   // reserves the last 10

        $this->assertSame('90.0000', $this->materials($first)[0][2]);
        $this->assertSame('10.0000', $this->materials($second)[0][2]);

        try {
            $this->send($second, [[$this->rm1, '30']]);
            $this->fail('An order took components reserved for another order.');
        } catch (\Throwable $exception) {
            $this->assertInstanceOf(InsufficientStockException::class, $exception);
        }

        $this->assertSame('100.0000', $this->onHand($this->rm1));
        // Within its own reservation it works.
        $this->send($second, [[$this->rm1, '10']]);
        $this->assertSame('90.0000', $this->onHand($this->rm1));
    }

    public function test_zero_and_negative_quantities_are_refused_on_every_component_move(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '5']]);
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();

        foreach (['0', '-1'] as $qty) {
            foreach ([
                fn () => $this->send($order, [[$this->rm1, $qty]]),
                fn () => $this->send($order, [[$this->rm1, $qty]], 'return'),
                fn () => $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, $qty)], $reason->id, CarbonImmutable::today(), (string) Str::uuid()),
            ] as $attempt) {
                try {
                    $attempt();
                    $this->fail("Quantity {$qty} was accepted.");
                } catch (ManufacturingException) {
                    $this->addToAssertionCount(1);
                }
            }
        }

        $this->assertSame('5.0000', $this->onHand($this->rm1, $this->sub));
    }

    public function test_a_write_off_beyond_what_is_at_the_subcontractor_is_refused_and_leaves_no_trace(): void
    {
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '5']]);
        $documents = StockDocument::query()->count();

        try {
            $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, '6')], $reason->id, CarbonImmutable::today(), 'wo-too-much');
            $this->fail('A write-off beyond the stock at the subcontractor was posted.');
        } catch (ManufacturingException $exception) {
            $this->assertStringContainsString('Only 5 pcs of RM-1 is at the subcontractor', $exception->getMessage());
        }

        $this->assertSame($documents, StockDocument::query()->count());
        $this->assertFalse(PostingRequest::query()->where('idempotency_key', 'wo-too-much')->exists());
        $this->assertSame([$this->rm1->id => '5.0000'], $this->orders()->componentsAtSubcontractor($order));
    }

    public function test_a_materials_override_beyond_the_subcontractor_stock_is_refused_unless_negative_stock_is_allowed(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);

        try {
            $this->receiveFg($order, '5', fee: '75', materials: [['item_id' => $this->rm1->id, 'qty' => '21']], key: 'over');
            $this->fail('The override exceeded the stock at the subcontractor.');
        } catch (ManufacturingException $exception) {
            $this->assertSame('materials', $exception->field());
        }

        $this->assertSame(0, InventoryJournalEntry::query()->where('production_order_id', $order->id)->count());
        $this->assertSame('20.0000', $this->onHand($this->rm1, $this->sub));

        $this->features(on: [Feature::NegativeStock]);
        $this->receiveFg($order, '5', materials: [['item_id' => $this->rm1->id, 'qty' => '21']], key: 'over-ok');
        $this->assertSame('-1.0000', $this->onHand($this->rm1, $this->sub));
    }

    // ================================================================== subcontract: atomicity, books

    public function test_a_failure_while_posting_the_output_rolls_back_the_issue_and_the_fee(): void
    {
        $this->features(on: [Feature::Lots, Feature::Expiry]);
        $fg = Item::factory()->lotTracked(expiry: true)->create(['sku' => 'FG-EXP', 'item_class' => ItemClass::FinishedGood, 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->bom($fg, '1', [[$this->rm1, '1']]);
        $order = $this->orders()->createSubcontract($this->planner, $this->data($fg, '4'));
        $this->send($order, [[$this->rm1, '4']]);
        $documents = StockDocument::query()->count();
        $journals = InventoryJournalEntry::query()->count();
        $moves = StockMove::query()->count();

        try {
            // No expiry date for an expiry-tracked finished good: the output step fails after issue + fee.
            $this->receiveFg($order, '2', fee: '30', key: 'boom');
            $this->fail('The receipt posted without the expiry date.');
        } catch (\Throwable $exception) {
            $this->assertNotInstanceOf(AssertionFailedError::class, $exception);
        }

        $this->assertSame($documents, StockDocument::query()->count());
        $this->assertSame($journals, InventoryJournalEntry::query()->count());
        $this->assertSame($moves, StockMove::query()->count());
        $this->assertSame('4.0000', $this->onHand($this->rm1, $this->sub));
        $order->refresh();
        $this->assertSame(['0.0000', '0.0000'], [$order->produced_qty, $order->external_cost]);
        $this->assertFalse(PostingRequest::query()->where('idempotency_key', 'boom')->exists());

        // The same key now succeeds with the expiry date.
        $this->orders()->receiveSubcontract($order, $this->planner, ['good_qty' => '2', 'fee_amount' => '30', 'fee_credit_account' => '2110', 'expiry_date' => now()->addYear()->toDateString(), 'date' => now()->toDateString(), 'idempotency_key' => 'boom']);
        $this->assertSame(2.0, (float) StockBalance::query()->where('item_id', $fg->id)->sum('qty_on_hand'));
    }

    public function test_wip_reconciles_to_zero_after_a_full_receipt_and_close_with_a_fee_variance(): void
    {
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '22'], [$this->rm2, '11']]);
        $this->receiveFg($order, '10', fee: '170');
        $this->send($order, [[$this->rm1, '2']], 'return');
        $this->orders()->close($order, $this->planner);

        $this->assertSame('0', $this->wipNet());
    }

    public function test_wip_reconciles_to_zero_for_a_standard_cost_finished_good(): void
    {
        $this->fg->costing_method = CostingMethod::Standard;
        $this->fg->standard_cost = '40';
        $this->fg->save();
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->receiveFg($order, '10', fee: '170');
        $this->assertSame('14', $this->wipNet(), 'Before close WIP holds actual cost minus the standard output.');
        $closed = $this->orders()->close($order, $this->planner);

        $this->assertSame('14.0000', $closed->variance);
        $this->assertSame('0', $this->wipNet());
        $this->assertSame('400', (string) BigDecimal::of($this->onHand($this->fg))->multipliedBy('40')->strippedOfTrailingZeros());
    }

    public function test_a_partial_receipt_with_scrap_closes_with_the_scrap_cost_in_variance_and_zero_wip(): void
    {
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '22'], [$this->rm2, '11']]);
        $this->receiveFg($order, '8', scrap: '2', fee: '120');
        $this->orders()->updateSubcontractQty($order, $this->planner, '8', '15');
        $this->send($order, [[$this->rm1, '2']], 'return');
        $closed = $this->orders()->close($order, $this->planner);

        $this->assertSame(ProductionOrderStatus::Closed, $closed->status);
        $this->assertSame('0', $this->wipNet());
        $this->assertSame([], $this->orders()->componentsAtSubcontractor($order));
    }

    public function test_external_cost_idempotency_and_edge_cases(): void
    {
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $date = CarbonImmutable::today();

        $first = $this->orders()->addExternalCost($order, '12.50', '2110', 'purchase_invoice', 9, $date, $this->planner, 'xc-1');
        $again = $this->orders()->addExternalCost($order, '12.50', '2110', 'purchase_invoice', 9, $date, $this->planner, 'xc-1');
        $this->assertEquals($first->journalEntryId, $again->journalEntryId);
        $this->assertSame(1, InventoryJournalEntry::query()->where('production_order_id', $order->id)->where('source_id', 9)->count());

        foreach ([
            fn () => $this->orders()->addExternalCost($order, '13.00', '2110', 'purchase_invoice', 9, $date, $this->planner, 'xc-1'),
            fn () => $this->orders()->addExternalCost($order, '12.50', '2999', 'purchase_invoice', 9, $date, $this->planner, 'xc-1'),
            fn () => $this->orders()->addExternalCost($order, '12.50', '2110', 'purchase_invoice', 10, $date, $this->planner, 'xc-1'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('The idempotency key was reused with other data.');
            } catch (DocumentStateException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->expectException(ManufacturingException::class);
        $this->orders()->addExternalCost($order, '0', '2110', 'purchase_invoice', 11, $date, $this->planner, 'xc-zero');
    }

    public function test_a_negative_fee_difference_after_close_reduces_the_variance_and_cancelled_orders_refuse_costs(): void
    {
        $order = $this->subcontract('10', '15');
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->receiveFg($order, '10', fee: '150');
        $closed = $this->orders()->close($order, $this->planner);
        $before = $closed->variance;

        $result = $this->orders()->addExternalCost($order, '-5', '2110', 'purchase_invoice', 3, CarbonImmutable::today(), $this->planner, 'xc-neg');

        $this->assertTrue($result->toVariance);
        $this->assertSame(['2110', '5185', '5.0000'], [$result->debitAccount, $result->creditAccount, (string) BigDecimal::of('5')->toScale(4)]);
        $this->assertSame((string) BigDecimal::of($before)->minus('5')->toScale(4), $order->refresh()->variance);

        $cancelled = $this->subcontract('1');
        $this->orders()->cancel($cancelled, $this->planner);
        $this->expectException(ManufacturingException::class);
        $this->orders()->addExternalCost($cancelled, '5', '2110', 'purchase_invoice', 4, CarbonImmutable::today(), $this->planner, 'xc-cancelled');
    }

    // ================================================================== subcontract: idempotency, frozen date

    public function test_a_reused_send_key_with_other_quantities_is_refused(): void
    {
        $order = $this->subcontract('10');
        $first = $this->send($order, [[$this->rm1, '5']], key: 'k-send');
        $this->assertSame($first->id, $this->send($order, [[$this->rm1, '5']], key: 'k-send')->id);

        $this->expectException(DocumentStateException::class);
        $this->send($order, [[$this->rm1, '6']], key: 'k-send');
    }

    public function test_the_frozen_date_applies_to_send_return_write_off_and_external_cost(): void
    {
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '5']]);
        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->toDateString();
        $settings->save();
        $today = CarbonImmutable::today();

        foreach ([
            fn () => $this->orders()->sendComponents($order, $this->planner, [$this->line($this->rm1, '1')], $today, 'f-send'),
            fn () => $this->orders()->returnComponents($order, $this->planner, [$this->line($this->rm1, '1')], $today, 'f-ret'),
            fn () => $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, '1')], $reason->id, $today, 'f-wo'),
            fn () => $this->orders()->addExternalCost($order, '5', '2110', 'purchase_invoice', 1, $today, $this->planner, 'f-xc'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('A posting inside the frozen period was accepted.');
            } catch (PostingDateException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame('5.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame(0, PostingRequest::query()->whereIn('idempotency_key', ['f-send', 'f-ret', 'f-wo', 'f-xc'])->count());
    }

    public function test_send_return_and_write_off_documents_cannot_be_reversed_from_the_inventory_screen(): void
    {
        $reason = ReasonCode::query()->where('code', 'DMG')->firstOrFail();
        $order = $this->subcontract('10');
        $sent = $this->send($order, [[$this->rm1, '10']]);
        $returned = $this->send($order, [[$this->rm1, '2']], 'return');
        $writtenOff = $this->orders()->writeOffComponents($order, $this->planner, [$this->line($this->rm1, '1')], $reason->id, CarbonImmutable::today(), 'wo-rev');

        foreach ([$sent, $returned, $writtenOff] as $document) {
            $this->assertFalse($this->manager->can('reverse', $document), $document->number);
            $this->actingAs($this->manager)->post(route('inventory.documents.reverse', $document))->assertForbidden();
        }

        $this->assertSame('7.0000', $this->onHand($this->rm1, $this->sub));
    }

    // ================================================================== in-house actions, lots, feature

    public function test_in_house_actions_are_refused_over_http_on_subcontract_orders(): void
    {
        $order = $this->subcontract('10');
        $this->send($order, [[$this->rm1, '5']]);
        $material = $order->materials()->firstOrFail();

        foreach ([
            ['manufacturing.orders.issue', ['lines' => [['material_id' => $material->id, 'qty' => '1']]]],
            ['manufacturing.orders.output', ['good_qty' => '1']],
            ['manufacturing.orders.return', ['return_lines' => [['material_id' => $material->id, 'qty' => '1']]]],
            ['manufacturing.orders.hours', ['operations' => [['id' => 1, 'actual_hours' => '1']]]],
            ['manufacturing.orders.release', []],
            ['manufacturing.orders.cancel', []],
        ] as [$route, $payload]) {
            $this->actingAs($this->planner)->post(route($route, $order), $payload)->assertSessionHasErrors('order');
        }

        $this->assertSame('5.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame('0.0000', $order->refresh()->produced_qty);
        $this->assertSame(ProductionOrderStatus::InProgress, $order->status);
    }

    public function test_lot_tracked_components_travel_and_are_consumed_by_lot_and_the_lot_fg_gets_a_lot_number(): void
    {
        $this->features(on: [Feature::Lots]);
        $lotComponent = Item::factory()->lotTracked()->create(['sku' => 'RM-LOT', 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->receive($lotComponent, '6', '3', lotNo: 'L-A');
        $this->receive($lotComponent, '6', '3', lotNo: 'L-B');
        $fg = Item::factory()->lotTracked()->create(['sku' => 'FG-LOT', 'item_class' => ItemClass::FinishedGood, 'base_uom_id' => ItemFactory::unitId('pcs')]);
        $this->bom($fg, '1', [[$lotComponent, '2']]);
        $order = $this->orders()->createSubcontract($this->planner, $this->data($fg, '5', '10'));

        $sent = $this->send($order, [[$lotComponent, '10']]);
        $this->assertSame(2, $sent->lines()->count());
        $this->assertSame([$lotComponent->id => '10.0000'], $this->orders()->componentsAtSubcontractor($order));

        $output = $this->receiveFg($order, '3', fee: '30');

        $this->assertSame([$lotComponent->id => '4.0000'], $this->orders()->componentsAtSubcontractor($order));
        $this->assertSame($order->number.'-01', $output->lines()->sole()->lot_no);
        $this->assertNotNull(Lot::query()->where('item_id', $fg->id)->first());
        // Nothing of the lot stock is available at the subcontractor.
        $this->assertSame(4.0, (float) StockBalance::query()->where('item_id', $lotComponent->id)->where('location_id', $this->sub->id)->sum('qty_on_hand'));
        // Returning more than the 4 left is refused.
        $this->expectException(ManufacturingException::class);
        $this->send($order, [[$lotComponent, '5']], 'return');
    }

    public function test_subcontract_service_calls_still_work_with_the_manufacturing_feature_off(): void
    {
        $order = $this->subcontract('10');
        $this->features(off: [Feature::Manufacturing]);

        // Purchasing gates the feature and the permissions; the service itself does not.
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->receiveFg($order, '5', fee: '75');

        $this->assertSame('5.0000', $this->onHand($this->fg));
    }

    // ================================================================== helpers

    /** Net WIP (1160) over every journal entry, incl. document journals. */
    private function wipNet(): string
    {
        $debit = InventoryJournalEntry::query()->where('debit_account', '1160')->sum('amount');
        $credit = InventoryJournalEntry::query()->where('credit_account', '1160')->sum('amount');

        return (string) BigDecimal::of((string) $debit)->minus((string) $credit)->strippedOfTrailingZeros();
    }

    private function dropship(Item $item, string $qty, ?string $cost, string $direction = 'delivery'): StockDocument
    {
        return app(DocumentService::class)->createDraft($this->clerk, DocumentType::Dropship, [
            'posting_date' => now()->toDateString(),
            'direction' => $direction,
            'partner_name' => 'Customer A',
            'lines' => [['item_id' => $item->id, 'qty' => $qty, 'uom_id' => $item->base_uom_id, 'unit_cost' => $cost]],
        ]);
    }

    private function subcontract(string $qty, string $fee = '15'): ProductionOrder
    {
        return $this->orders()->createSubcontract($this->planner, $this->data($this->fg, $qty, $fee));
    }

    /** @return array<string, mixed> */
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
    private function receiveFg(ProductionOrder $order, string $good, string $scrap = '0', string $fee = '0', ?array $materials = null, ?string $key = null): StockDocument
    {
        return $this->orders()->receiveSubcontract($order, $this->planner, array_filter([
            'good_qty' => $good,
            'scrap_qty' => $scrap,
            'fee_amount' => $fee,
            'fee_credit_account' => '2110',
            'materials' => $materials,
            'date' => now()->toDateString(),
            'idempotency_key' => $key ?? (string) Str::uuid(),
        ], fn ($value): bool => $value !== null));
    }

    /** @return list<array{0: int, 1: string, 2: string}> */
    private function materials(ProductionOrder $order): array
    {
        return $order->materials()->orderBy('item_id')->get()->map(fn ($material): array => [$material->item_id, $material->required_qty, $material->reserved_qty])->all();
    }
}
