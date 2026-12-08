<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\Tracking;
use App\Inventory\Exceptions\DocumentStateException;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\ApprovalStep;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\PostingRequest;
use App\Models\ProductionOrder;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\Role;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\ReceivingService;
use App\Purchasing\SubcontractPresenter;
use App\Purchasing\SubcontractService;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Feature\Manufacturing\ManufacturingTestHelpers;
use Tests\TestCase;

/**
 * Subcontracting phase B: supplier location, production order on approval, operations, fee invoice, close guard.
 * Per finished unit: 2 pcs RM-1 + 1 kg RM-2 with 10 % scrap (1.1 kg); RM-1 costs 10, RM-2 costs 4; fee 15.
 */
class SubcontractOperationsTest extends TestCase
{
    use LazilyRefreshDatabase;
    use ManufacturingTestHelpers;

    private User $buyer;

    private User $admin;

    private Supplier $contractor;

    private Location $sub;

    private Item $fg;

    private Item $rm1;

    private Item $rm2;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->setUpManufacturing();
        $this->features(off: [Feature::AdjustmentApproval]);
        $this->purchasingFeature(PurchasingFeature::Subcontracting, true);
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->admin = User::factory()->admin()->create();
        $this->contractor = Supplier::factory()->create(['code' => 'ACME', 'name' => 'Acme Packers', 'is_subcontractor' => true, 'price_tolerance_pct' => '10']);
        $this->sub = app(SubcontractService::class)->ensureLocation($this->contractor);
        $this->fg = $this->item('FG-1', ItemClass::FinishedGood);
        $this->rm1 = $this->item('RM-1');
        $this->rm2 = $this->item('RM-2', ItemClass::RawMaterial, 'kg');
        $this->bom($this->fg, '1', [[$this->rm1, '2'], [$this->rm2, '1', '10']]);
        $this->receive($this->rm1, '100', '10');
        $this->receive($this->rm2, '50', '4');
    }

    // ------------------------------------------------------------------ supplier flag

    public function test_flagging_a_supplier_creates_its_location_once_and_the_page_shows_it(): void
    {
        $input = ['code' => 'subco', 'name' => 'Sunrise Contract Packers', 'vat_status' => 'vat', 'payment_terms_days' => 30, 'currency' => 'PHP', 'match_mode' => 'three_way', 'default_line_type' => 'service', 'is_preferred' => false, 'is_subcontractor' => true];

        $this->actingAs($this->buyer)->post(route('purchasing.suppliers.store'), $input)->assertSessionHasNoErrors();
        $supplier = Supplier::query()->where('code', 'SUBCO')->sole();
        $location = Location::query()->findOrFail($supplier->subcontract_location_id);
        $this->assertSame(LocationType::Subcontractor, $location->type);
        $this->assertSame('SUB-SUBCO', $location->code);
        $this->assertSame($supplier->id, $location->supplier_id);

        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $supplier), [...$input, 'code' => 'SUBCO', 'name' => 'Renamed'])->assertSessionHasNoErrors();
        $this->assertSame($location->id, $supplier->refresh()->subcontract_location_id);
        $this->assertSame(1, Location::query()->where('supplier_id', $supplier->id)->count());

        $this->actingAs($this->buyer)->get(route('purchasing.suppliers.show', $supplier))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('supplier.subcontract_location', 'SUB-SUBCO'));
    }

    public function test_an_existing_flagged_supplier_gets_its_location_on_the_next_save(): void
    {
        $old = Supplier::factory()->create(['is_subcontractor' => true]);
        $this->assertNull($old->subcontract_location_id);

        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $old), $this->supplierInput($old, true))->assertSessionHasNoErrors();

        $this->assertNotNull($old->refresh()->subcontract_location_id);
    }

    public function test_unflagging_is_refused_with_open_subcontract_lines_or_stock_at_the_location(): void
    {
        $order = $this->approvedOrder();
        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $this->contractor), $this->supplierInput($this->contractor, false))
            ->assertSessionHasErrors(['is_subcontractor' => "Acme Packers still has open subcontract lines ({$order->number}). Close or cancel them before removing the subcontractor flag."]);
        $this->assertTrue($this->contractor->refresh()->is_subcontractor);

        // Components still sit there after the order was cancelled elsewhere: stock blocks it too.
        $this->send($order, [[$this->rm1, '4']]);
        $order->forceFill(['status' => PurchaseOrderStatus::Cancelled])->save();
        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $this->contractor), $this->supplierInput($this->contractor, false))
            ->assertSessionHasErrors(['is_subcontractor' => "Stock is still at Acme Packers's subcontractor location. Return or write it off before removing the subcontractor flag."]);

        $order->forceFill(['status' => PurchaseOrderStatus::Sent])->save();
        $this->returnComponents($order, [[$this->rm1, '4']]);
        $order->forceFill(['status' => PurchaseOrderStatus::Cancelled])->save();
        $this->actingAs($this->buyer)->put(route('purchasing.suppliers.update', $this->contractor), $this->supplierInput($this->contractor, false))->assertSessionHasNoErrors();
        $this->assertFalse($this->contractor->refresh()->is_subcontractor);
    }

    // ------------------------------------------------------------------ approval, amendment, cancel

    public function test_approval_creates_a_released_subcontract_order_with_quantities_locations_and_fee(): void
    {
        $order = $this->approvedOrder();
        $line = $order->lines()->sole();
        $production = ProductionOrder::query()->findOrFail($line->production_order_id);

        $this->assertSame(ProductionOrderStatus::Released, $production->status);
        $this->assertSame('10.0000', $production->planned_qty);
        $this->assertSame($this->stock->id, $production->source_location_id);
        $this->assertSame($this->sub->id, $production->consume_location_id);
        $this->assertSame($this->stock->id, $production->output_location_id);
        $this->assertSame($line->id, $production->purchase_order_line_id);
        $this->assertSame('15.000000', $production->bom_snapshot['external_unit_cost']);
        $this->assertSame(['20.0000', '11.0000'], $production->materials()->orderBy('line_no')->pluck('required_qty')->all());
    }

    public function test_the_fee_is_net_of_vat_times_fx_and_the_line_location_is_the_source(): void
    {
        $this->purchasingFeature(PurchasingFeature::MultiCurrency, true);
        $settings = PurchasingSetting::current();
        $settings->prices_include_vat = true;
        $settings->save();
        $bin = $this->secondLocation();

        $order = $this->approvedOrder(extra: ['deliver_to_location_id' => $bin->id], header: ['currency' => 'USD', 'fx_rate' => '56'], price: '11.2');
        $production = ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id);

        // 11.20 incl. 12 % VAT = 10.00 net × 56.
        $this->assertSame('560.000000', $production->bom_snapshot['external_unit_cost']);
        $this->assertSame($bin->id, $production->source_location_id);
        $this->assertSame($bin->id, $production->output_location_id);
    }

    public function test_an_approved_amendment_updates_the_order_and_cannot_go_below_received(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();

        app(PurchaseOrderService::class)->amend($order, $this->buyer, $this->payload(extra: ['id' => $line->id, 'qty' => '12', 'unit_price' => '16']), 'More');
        $this->approveAll($order);

        $production = ProductionOrder::query()->findOrFail($line->refresh()->production_order_id);
        $this->assertSame('12.0000', $production->planned_qty);
        $this->assertSame('16.000000', $production->bom_snapshot['external_unit_cost']);
        $this->assertSame(['24.0000', '13.2000'], $production->materials()->orderBy('line_no')->pluck('required_qty')->all());
        $this->assertSame(1, ProductionOrder::query()->count());

        $this->sendAll($order->refresh());
        $this->receiveFg($order, '10');
        $this->expectExceptionMessage('The qty cannot go below the 10.0000 already received.');
        app(PurchaseOrderService::class)->amend($order->refresh(), $this->buyer, $this->payload(extra: ['id' => $line->id, 'qty' => '9', 'unit_price' => '16']), 'Less');
    }

    public function test_cancelling_the_order_cancels_the_production_order_once_nothing_is_at_the_subcontractor(): void
    {
        $order = $this->approvedOrder();
        $production = ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id);

        $this->send($order, [[$this->rm1, '2']]);
        $this->actingAs($this->buyer)->post(route('purchasing.orders.cancel', $order), ['reason' => 'Not needed'])
            ->assertSessionHasErrors('reason');
        $this->assertStringContainsString('Return or write off components still at the subcontractor', (string) session('errors')->first('reason'));
        $this->assertSame(PurchaseOrderStatus::Approved, $order->refresh()->status);
        $this->assertSame(ProductionOrderStatus::InProgress, $production->refresh()->status);

        // Everything sent came back and nothing was received: the order can be cancelled after all.
        $this->returnComponents($order, [[$this->rm1, '2']]);
        $this->actingAs($this->buyer)->post(route('purchasing.orders.cancel', $order), ['reason' => 'Not needed'])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Cancelled, $order->refresh()->status);
        $this->assertSame(ProductionOrderStatus::Cancelled, $production->refresh()->status);

        $other = $this->approvedOrder();
        $this->actingAs($this->buyer)->post(route('purchasing.orders.cancel', $other), ['reason' => 'Not needed'])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Cancelled, $other->refresh()->status);
        $this->assertSame(ProductionOrderStatus::Cancelled, ProductionOrder::query()->findOrFail($other->lines()->sole()->production_order_id)->status);
    }

    // ------------------------------------------------------------------ send / return / write off

    public function test_send_and_return_post_transfers_and_need_create_and_post(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();

        $this->actingAs($this->userWith(['inventory.documents.create']))
            ->post(route('purchasing.orders.subcontract.send-components', $order), $this->componentsPayload($line, [[$this->rm1, '20']]))
            ->assertForbidden();

        $this->actingAs($this->userWith(['inventory.documents.create', 'inventory.documents.post']))
            ->post(route('purchasing.orders.subcontract.send-components', $order), $this->componentsPayload($line, [[$this->rm1, '20'], [$this->rm2, '11']]))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchasing.orders.show', $order));

        $transfer = StockDocument::query()->where('doc_type', DocumentType::Transfer)->sole();
        $this->assertSame(DocumentStatus::Posted, $transfer->status);
        $this->assertSame('20.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame('80.0000', $this->onHand($this->rm1));

        $this->actingAs($this->admin)
            ->post(route('purchasing.orders.subcontract.return-components', $order), $this->componentsPayload($line, [[$this->rm1, '5']]))
            ->assertSessionHasNoErrors();
        $this->assertSame('15.0000', $this->onHand($this->rm1, $this->sub));

        // Not more than is there.
        $this->actingAs($this->admin)
            ->post(route('purchasing.orders.subcontract.return-components', $order), $this->componentsPayload($line, [[$this->rm1, '16']]))
            ->assertSessionHasErrors('lines');
        $this->assertSame(2, StockDocument::query()->where('doc_type', DocumentType::Transfer)->count());
    }

    public function test_the_same_submission_twice_posts_once_and_a_reused_key_with_other_quantities_is_refused(): void
    {
        $order = $this->sentOrder();
        $payload = $this->componentsPayload($order->lines()->sole(), [[$this->rm1, '4']]);

        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $payload)->assertSessionHasNoErrors();
        $this->assertSame('4.0000', $this->onHand($this->rm1, $this->sub));

        $payload['lines'][0]['qty'] = '5';
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $payload)->assertSessionHasErrors('idempotency_key');
    }

    public function test_serial_tracked_components_are_refused(): void
    {
        $order = $this->sentOrder();
        $this->rm1->forceFill(['tracking' => Tracking::Serial])->save();

        $this->actingAs($this->admin)
            ->post(route('purchasing.orders.subcontract.send-components', $order), $this->componentsPayload($order->lines()->sole(), [[$this->rm1, '1']]))
            ->assertSessionHasErrors(['lines.0.item_id' => 'RM-1 is serial-tracked; serial-tracked components cannot be sent to a subcontractor yet.']);
    }

    public function test_write_off_posts_a_scrap_document_and_needs_approve_when_adjustment_approval_is_on(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->send($order, [[$this->rm1, '6']]);
        $reason = ReasonCode::query()->where('status', 'active')->orderBy('id')->firstOrFail();
        $payload = [...$this->componentsPayload($line, [[$this->rm1, '2']]), 'reason_code_id' => $reason->id];

        $this->actingAs($this->userWith(['inventory.documents.create']))->post(route('purchasing.orders.subcontract.write-off', $order), $payload)->assertForbidden();
        // A write-off creates and posts a scrap document: post alone is not enough.
        $this->actingAs($this->userWith(['inventory.documents.post']))->post(route('purchasing.orders.subcontract.write-off', $order), $payload)->assertForbidden();
        $this->actingAs($this->userWith(['inventory.documents.create', 'inventory.documents.post']))->post(route('purchasing.orders.subcontract.write-off', $order), $payload)->assertSessionHasNoErrors();

        $scrap = StockDocument::query()->where('doc_type', DocumentType::Scrap)->sole();
        $this->assertSame(DocumentStatus::Posted, $scrap->status);
        $this->assertSame('4.0000', $this->onHand($this->rm1, $this->sub));

        $this->features(on: [Feature::AdjustmentApproval]);
        $payload['idempotency_key'] = (string) Str::uuid();
        $this->actingAs($this->userWith(['inventory.documents.create', 'inventory.documents.post']))->post(route('purchasing.orders.subcontract.write-off', $order), $payload)->assertForbidden();
        $this->actingAs($this->userWith(['inventory.documents.create', 'inventory.documents.post', 'inventory.adjustments.approve']))->post(route('purchasing.orders.subcontract.write-off', $order), $payload)->assertSessionHasNoErrors();
        $this->assertSame('2.0000', $this->onHand($this->rm1, $this->sub));
    }

    public function test_write_off_needs_create_in_the_panel_and_takes_only_the_reason_codes_the_panel_offers(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->send($order, [[$this->rm1, '6']]);

        $this->actingAs($this->userWith(['purchasing.orders.view', 'inventory.documents.post']))->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('subcontracting.lines.0.can.write_off', false));

        $return = ReasonCode::query()->create(['company_id' => $order->company_id, 'code' => 'RET-X', 'name' => 'Customer return', 'affects' => 'return', 'status' => 'active']);
        $offered = [];
        $this->actingAs($this->admin)->get(route('purchasing.orders.show', $order))
            ->assertInertia(function (AssertableInertia $page) use (&$offered) {
                $offered = array_column($page->toArray()['props']['subcontracting']['reasonCodes'], 'id');

                return $page;
            });
        $this->assertNotContains($return->id, $offered);
        $this->assertNotEmpty($offered);

        $payload = [...$this->componentsPayload($line, [[$this->rm1, '2']]), 'reason_code_id' => $return->id];
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.write-off', $order), $payload)
            ->assertSessionHasErrors(['reason_code_id' => 'Choose an active scrap or adjustment reason code.']);
        $this->assertSame(0, StockDocument::query()->where('doc_type', DocumentType::Scrap)->count());

        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.write-off', $order), [...$payload, 'reason_code_id' => $offered[0]])->assertSessionHasNoErrors();
        $this->assertSame('4.0000', $this->onHand($this->rm1, $this->sub));
    }

    // ------------------------------------------------------------------ receive

    public function test_receiving_issues_at_the_subcontractor_books_the_fee_and_updates_the_line(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->sendAll($order);

        $this->actingAs($this->userWith(['inventory.documents.create']))
            ->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($line, '8', '1'))
            ->assertForbidden();
        $this->actingAs($this->userWith(['inventory.documents.create', 'inventory.documents.post']))
            ->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($line, '8', '1'))
            ->assertSessionHasNoErrors();

        $production = ProductionOrder::query()->findOrFail($line->production_order_id);
        // BOM × (8 + 1): 18 pcs and 9.9 kg used at the subcontractor.
        $this->assertSame('2.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame('1.1000', $this->onHand($this->rm2, $this->sub));
        $this->assertSame('8.0000', $this->onHand($this->fg));
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::ProductionIssue)->where('from_location_id', $this->sub->id)->count());
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->count());
        // Fee for the good qty only: 8 × 15 = 120, Dr WIP / Cr GRNI.
        $this->assertSame([['1160', '2110', '120.0000']], $this->feeJournals($production));
        $this->assertSame('8.0000', $line->refresh()->qty_received);
        $this->assertSame('1.0000', $line->scrap_qty);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        // The last 2 need 4 pcs and 2.2 kg: top up what the scrap ate.
        $this->send($order, [[$this->rm1, '2'], [$this->rm2, '1.1']]);
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($line, '2'))->assertSessionHasNoErrors();
        $this->assertSame('10.0000', $line->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
        $this->assertSame(ProductionOrderStatus::Completed, $production->refresh()->status);
    }

    public function test_reported_materials_replace_the_bom_quantities(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->sendAll($order);

        $payload = [...$this->receivePayload($line, '5'), 'materials' => [['item_id' => $this->rm1->id, 'qty' => '11'], ['item_id' => $this->rm2->id, 'qty' => '6']]];
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $payload)->assertSessionHasNoErrors();

        $this->assertSame('9.0000', $this->onHand($this->rm1, $this->sub));
        $this->assertSame('5.0000', $this->onHand($this->rm2, $this->sub));
    }

    public function test_good_qty_beyond_the_tolerance_is_refused_and_a_replay_counts_once(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->sendAll($order);
        $inventory = InventorySetting::current();
        $inventory->over_receipt_tolerance_pct = '0';
        $inventory->save();

        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($line, '11'))
            ->assertSessionHasErrors(['good_qty' => 'Received qty is 10% over the purchase order (tolerance 0%).']);
        $this->assertSame(0, StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->count());
        $this->assertSame('0.0000', $line->refresh()->qty_received);

        $payload = $this->receivePayload($line, '4');
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $payload)->assertSessionHasNoErrors();
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->count());
        $this->assertSame('4.0000', $line->refresh()->qty_received);
    }

    public function test_receiving_needs_a_sent_order(): void
    {
        $order = $this->approvedOrder();
        $this->send($order, [[$this->rm1, '2'], [$this->rm2, '1.1']]);

        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($order->lines()->sole(), '1'))
            ->assertSessionHasErrors('good_qty');
    }

    // ------------------------------------------------------------------ fee invoice

    public function test_an_invoice_price_difference_goes_to_wip_and_voiding_takes_it_back(): void
    {
        $order = $this->fullyReceivedOrder();
        $production = ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id);
        $invoice = $this->postedInvoice($order, '16');

        // Invoice journal as for stock lines: GRNI 150 at the PO price, PPV 10.
        $this->assertSame('150.0000', PurchaseJournalEntry::query()->where('source_id', $invoice->id)->where('debit_account', '2110')->value('amount'));
        $this->assertSame('10.0000', PurchaseJournalEntry::query()->where('source_id', $invoice->id)->where('debit_account', '5180')->value('amount'));
        // ...and the difference moves from PPV into the order's WIP.
        $this->assertContains(['1160', '5180', '10.0000'], $this->feeJournals($production));
        $this->assertSame('160.0000', $production->refresh()->external_cost);

        app(SupplierInvoiceService::class)->void($invoice->refresh(), User::factory()->withRole('accountant')->create(), 'Wrong price');
        $this->assertContains(['5180', '1160', '10.0000'], $this->feeJournals($production));
        $this->assertSame('150.0000', $production->refresh()->external_cost);
    }

    public function test_an_invoice_price_difference_after_the_order_closed_goes_to_production_variance(): void
    {
        $order = $this->fullyReceivedOrder();
        $production = ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id);
        $this->orders()->close($production, $this->planner);

        $invoice = $this->postedInvoice($order, '14');

        // 1.00 under the PO fee × 10: Dr PPV / Cr production variance.
        $this->assertContains(['5180', '5185', '10.0000'], $this->feeJournals($production));

        app(SupplierInvoiceService::class)->void($invoice->refresh(), User::factory()->withRole('accountant')->create(), 'Wrong price');
        $this->assertContains(['5185', '5180', '10.0000'], $this->feeJournals($production));
    }

    public function test_subcontract_lines_match_three_way_against_the_good_qty_received(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->sendAll($order);
        $this->receiveFg($order, '4');

        $ok = app(SupplierInvoiceService::class)->create($this->buyer, $this->invoicePayload($line, '4', '15'), true);
        $this->assertSame('matched', $ok->status->value);

        $invoice = app(SupplierInvoiceService::class)->create($this->buyer, $this->invoicePayload($line, '1', '15'), true);
        $this->assertSame('exception', $invoice->status->value);
        $this->assertSame('qty', $invoice->exception_type?->value);
    }

    // ------------------------------------------------------------------ close

    public function test_closing_is_refused_while_components_are_at_the_subcontractor_then_closes_the_order(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->sendAll($order);
        $this->receiveFg($order, '8');
        $production = ProductionOrder::query()->findOrFail($line->production_order_id);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $order), ['reason' => 'Short'])
            ->assertSessionHasErrors(['reason' => "Line 1: components are still at the subcontractor for {$production->number} (RM-1 4 pcs, RM-2 2.2 kg). Return or write them off before closing {$order->number}."]);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        $this->returnComponents($order, [[$this->rm1, '4'], [$this->rm2, '2.2']]);
        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $order), ['reason' => 'Short'])->assertSessionHasNoErrors();

        $this->assertSame(PurchaseOrderStatus::Closed, $order->refresh()->status);
        $production->refresh();
        $this->assertSame(ProductionOrderStatus::Closed, $production->status);
        $this->assertSame('8.0000', $production->planned_qty);
    }

    public function test_closing_an_order_that_never_sent_anything_cancels_the_production_order(): void
    {
        $order = $this->sentOrder();

        app(ReceivingService::class)->close($order, $this->buyer, 'Not needed');

        $this->assertSame(ProductionOrderStatus::Cancelled, ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id)->status);
    }

    public function test_closing_an_order_whose_components_all_came_back_cancels_the_production_order(): void
    {
        $order = $this->sentOrder();
        $this->send($order, [[$this->rm1, '20']]);
        $this->returnComponents($order, [[$this->rm1, '20']]);

        app(ReceivingService::class)->close($order->refresh(), $this->buyer, 'Supplier could not do it');

        $this->assertSame(ProductionOrderStatus::Cancelled, ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id)->status);
    }

    // ------------------------------------------------------------------ pages and toggle

    public function test_the_order_page_shows_components_documents_and_operations(): void
    {
        $order = $this->sentOrder();
        $this->send($order, [[$this->rm1, '20']]);
        $production = ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id);

        $this->actingAs($this->admin)->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('subcontracting.lines.0.production_order.number', $production->number)
                ->where('subcontracting.lines.0.production_order.consume', 'SUB-ACME')
                ->where('subcontracting.lines.0.components.0.sent', '20')
                ->where('subcontracting.lines.0.components.0.at_subcontractor', '20')
                ->where('subcontracting.lines.0.components.1.to_send_raw', '11')
                ->where('subcontracting.lines.0.documents.0.type', DocumentType::Transfer->label())
                ->where('subcontracting.lines.0.can', ['send' => true, 'return' => true, 'write_off' => true, 'receive' => true]));

        $this->actingAs($this->buyer)->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('subcontracting.lines.0.can', ['send' => false, 'return' => false, 'write_off' => false, 'receive' => false]));
    }

    public function test_the_at_subcontractors_page_lists_stock_and_orders_with_values_only_for_cost_viewers(): void
    {
        $order = $this->sentOrder();
        $this->send($order, [[$this->rm1, '20']]);

        $this->actingAs($this->admin)->get(route('purchasing.subcontractors.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/subcontractors/index')
                ->where('stock.0.location', 'SUB-ACME')
                ->where('stock.0.item', 'RM-1 RM-1 name')
                ->where('stock.0.qty', '20 pcs')
                ->where('stock.0.value', '200.00')
                ->where('summary.value', '200.00')
                ->where('summary.open_lines', 1)
                ->where('orders.0.purchase_order', $order->number)
                ->where('orders.0.qty', '20 pcs')
                ->where('orders.0.status', 'open'));

        $this->actingAs($this->userWith(['purchasing.orders.view']))->get(route('purchasing.subcontractors.index', ['location' => $this->sub->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.location', $this->sub->id)
                ->where('stock.0.value', null)
                ->where('summary.value', null));

        $this->actingAs($this->userWith(['inventory.costs.view']))->get(route('purchasing.subcontractors.index'))->assertForbidden();
    }

    public function test_with_the_toggle_off_everything_is_hidden_and_every_route_refuses(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->purchasingFeature(PurchasingFeature::Subcontracting, false);

        $this->actingAs($this->admin)->get(route('purchasing.subcontractors.index'))->assertNotFound();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $this->componentsPayload($line, [[$this->rm1, '1']]))->assertNotFound();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.return-components', $order), $this->componentsPayload($line, [[$this->rm1, '1']]))->assertNotFound();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.write-off', $order), [...$this->componentsPayload($line, [[$this->rm1, '1']]), 'reason_code_id' => 1])->assertNotFound();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($line, '1'))->assertNotFound();
        $this->actingAs($this->admin)->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('subcontracting', null));
        $this->assertSame('0.0000', $this->onHand($this->rm1, $this->sub));
    }

    // ------------------------------------------------------------------ QA fixes

    public function test_two_identical_receipts_with_their_own_keys_both_count_and_a_replay_does_not(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $this->sendAll($order);

        // Every page load hands the panel a new key (the panel puts it into a dialog each time it opens).
        $keys = [];

        foreach ([1, 2] as $visit) {
            $this->actingAs($this->admin)->get(route('purchasing.orders.show', $order))
                ->assertInertia(function (AssertableInertia $page) use (&$keys) {
                    $keys[] = $page->toArray()['props']['subcontracting']['idempotencyKey'];

                    return $page;
                });
        }

        $this->assertNotSame($keys[0], $keys[1]);

        $first = [...$this->receivePayload($line, '3'), 'idempotency_key' => $keys[0]];
        $second = [...$this->receivePayload($line, '3'), 'idempotency_key' => $keys[1]];
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $first)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $second)->assertSessionHasNoErrors();
        $this->assertSame('6.0000', $line->refresh()->qty_received);
        $this->assertSame(2, StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->count());

        // The same submission again (a double click, a retried request) is a replay.
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $second)->assertSessionHasNoErrors();
        $this->assertSame('6.0000', $line->refresh()->qty_received);
        $this->assertSame(2, StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->count());
        $this->assertSame('6.0000', ProductionOrder::query()->findOrFail($line->production_order_id)->produced_qty);
    }

    public function test_keys_are_company_scoped_uuids_within_the_posting_key_column(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $payload = $this->componentsPayload($line, [[$this->rm1, '4']]);

        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), [...$payload, 'idempotency_key' => 'not-a-uuid'])
            ->assertSessionHasErrors('idempotency_key');
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), [...$payload, 'idempotency_key' => str_repeat('k', 100)])
            ->assertSessionHasErrors('idempotency_key');
        $this->assertSame('0.0000', $this->onHand($this->rm1, $this->sub));

        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $payload)->assertSessionHasNoErrors();
        $key = "pur-sc:{$order->company_id}:send:{$line->id}:{$payload['idempotency_key']}";
        $this->assertTrue(PostingRequest::query()->where('idempotency_key', $key)->exists());
        $this->assertLessThanOrEqual(100, strlen(SubcontractService::key('write_off', PHP_INT_MAX, PHP_INT_MAX, (string) Str::uuid())));
    }

    public function test_retrying_a_lost_final_receipt_or_send_returns_the_first_result(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $send = $this->componentsPayload($line, [[$this->rm1, '20'], [$this->rm2, '11']]);
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $send)->assertSessionHasNoErrors();
        $inventory = InventorySetting::current();
        $inventory->over_receipt_tolerance_pct = '0';
        $inventory->save();

        $receipt = $this->receivePayload($line, '10');
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $receipt)->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);

        // The response was lost: the same submissions come again on a received order, beyond any tolerance.
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $receipt)->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.send-components', $order), $send)->assertSessionHasNoErrors();
        $this->assertSame('10.0000', $line->refresh()->qty_received);
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::ProductionOutput)->count());
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::Transfer)->count());

        // A new submission is still refused.
        $this->actingAs($this->admin)->post(route('purchasing.orders.subcontract.receive', $order), $this->receivePayload($line, '1'))->assertSessionHasErrors('good_qty');
    }

    public function test_an_amendment_that_changes_the_item_replaces_the_subcontract_order_or_drops_it_for_another_type(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $old = ProductionOrder::query()->findOrFail($line->production_order_id);
        $fg2 = $this->item('FG-2', ItemClass::FinishedGood);
        $this->bom($fg2, '1', [[$this->rm1, '3']]);

        app(PurchaseOrderService::class)->amend($order, $this->buyer, $this->payload(extra: ['id' => $line->id, 'item_id' => $fg2->id, 'uom_id' => $fg2->base_uom_id]), 'Other product');
        $this->approveAll($order);

        $this->assertSame(ProductionOrderStatus::Cancelled, $old->refresh()->status);
        $new = ProductionOrder::query()->findOrFail($line->refresh()->production_order_id);
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame($fg2->id, $new->item_id);
        $this->assertSame($line->id, $new->purchase_order_line_id);
        $this->assertSame(['30.0000'], $new->materials()->pluck('required_qty')->all());

        // No longer a subcontract line: the order is cancelled and none replaces it.
        app(PurchaseOrderService::class)->amend($order->refresh(), $this->buyer, $this->payload(extra: ['id' => $line->id, 'line_type' => 'service', 'item_id' => null, 'uom_id' => null, 'uom_label' => 'lot', 'description' => 'Packing service', 'expense_account' => '6100 Services']), 'Service only');
        $this->approveAll($order);

        $this->assertSame(ProductionOrderStatus::Cancelled, $new->refresh()->status);
        $this->assertNull($line->refresh()->production_order_id);
        $this->assertSame(0, ProductionOrder::query()->whereNotIn('status', [ProductionOrderStatus::Cancelled->value])->count());
    }

    public function test_an_amendment_cannot_change_the_item_or_bom_once_components_are_at_the_subcontractor(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->sole();
        $production = ProductionOrder::query()->findOrFail($line->production_order_id);
        $fg2 = $this->item('FG-2', ItemClass::FinishedGood);
        $this->bom($fg2, '1', [[$this->rm1, '3']]);
        $amended = $this->payload(extra: ['id' => $line->id, 'item_id' => $fg2->id, 'uom_id' => $fg2->base_uom_id]);

        // Raised before anything was sent, approved after components went out: refused at approval.
        app(PurchaseOrderService::class)->amend($order, $this->buyer, $amended, 'Other product');
        $this->send($order, [[$this->rm1, '2']]);

        try {
            $this->approveAll($order);
            $this->fail('The amendment was applied with components at the subcontractor.');
        } catch (DocumentStateException $exception) {
            $this->assertStringContainsString('Return or write off components still at the subcontractor', $exception->getMessage());
        }

        $this->assertSame($production->id, $line->refresh()->production_order_id);
        $this->assertSame($this->fg->id, $line->item_id);
        $this->assertNotSame(ProductionOrderStatus::Cancelled, $production->refresh()->status);

        // Raised now: refused straight away.
        $fresh = $this->sentOrder();
        $freshLine = $fresh->lines()->sole();
        $this->send($fresh, [[$this->rm1, '2']]);
        $this->actingAs($this->buyer)->post(route('purchasing.orders.amend', $fresh), [...$this->payload(extra: ['id' => $freshLine->id, 'item_id' => $fg2->id, 'uom_id' => $fg2->base_uom_id]), 'change_note' => 'Other product'])
            ->assertSessionHasErrors('lines.0.item_id');
        $this->assertStringContainsString('cannot change: components are at the subcontractor', (string) session('errors')->first('lines.0.item_id'));
        $this->assertNull($fresh->refresh()->pending_revision);
    }

    public function test_a_draft_cannot_keep_its_subcontract_lines_under_a_supplier_that_is_not_a_subcontractor(): void
    {
        $service = app(PurchaseOrderService::class);
        $draft = $service->createDraft($this->buyer, $this->payload());
        $plain = Supplier::factory()->create(['is_subcontractor' => false]);
        $payload = $this->payload(extra: ['id' => $draft->lines()->sole()->id]);
        $payload['supplier_id'] = $plain->id;

        $this->actingAs($this->buyer)->put(route('purchasing.orders.update', $draft), $payload)
            ->assertSessionHasErrors(['lines.0.line_type' => 'Subcontract lines need a supplier flagged as a subcontractor.']);
        $this->assertSame($this->contractor->id, $draft->refresh()->supplier_id);
    }

    public function test_the_at_subcontractors_page_reads_items_once_and_caps_the_open_orders_per_location(): void
    {
        $order = $this->sentOrder();
        $this->send($order, [[$this->rm1, '2'], [$this->rm2, '1']]);
        $itemQueries = function (): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($this->admin)->get(route('purchasing.subcontractors.index'))->assertOk();
            $count = count(array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/from [`"]items[`"]/', $query['query']) === 1));
            DB::disableQueryLog();

            return $count;
        };
        $one = $itemQueries();
        $this->assertGreaterThan(0, $one, 'The matcher must see the items query.');

        foreach ([1, 2] as $more) {
            $this->send($this->sentOrder(), [[$this->rm1, '2'], [$this->rm2, '1']]);
        }

        $this->assertSame($one, $itemQueries(), 'Items are read once for all the orders on the page.');

        $this->actingAs($this->admin)->get(route('purchasing.subcontractors.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('more', [])->where('summary.open_lines', 3)->has('orders', 6));

        // More open orders than the page reads at one location: the oldest are listed, the rest is a note.
        $template = ProductionOrder::query()->orderBy('id')->firstOrFail();

        foreach (range(1, SubcontractPresenter::ORDERS_PER_LOCATION - 2) as $copy) {
            $template->replicate()->forceFill(['number' => 'SC-COPY-'.$copy, 'purchase_order_line_id' => null])->save();
        }

        $this->actingAs($this->admin)->get(route('purchasing.subcontractors.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('more', [['location' => 'SUB-ACME', 'count' => 1]])
                ->where('summary.open_lines', 3)
                ->has('orders', 6));
    }

    public function test_production_order_links_need_the_manufacturing_view_key(): void
    {
        $order = $this->sentOrder();
        $this->send($order, [[$this->rm1, '2']]);

        $this->actingAs($this->admin)->get(route('purchasing.subcontractors.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.view_production_orders', true));
        $this->actingAs($this->admin)->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('subcontracting.can.view_production_orders', true));

        $viewer = $this->userWith(['purchasing.orders.view']);
        $this->actingAs($viewer)->get(route('purchasing.subcontractors.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.view_production_orders', false)->where('orders.0.production_order', ProductionOrder::query()->value('number')));
        $this->actingAs($viewer)->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('subcontracting.can.view_production_orders', false));
    }

    public function test_voiding_dates_the_fee_reversal_like_the_invoice_reversal_journal(): void
    {
        $order = $this->fullyReceivedOrder();
        $production = ProductionOrder::query()->findOrFail($order->lines()->sole()->production_order_id);
        $service = app(SupplierInvoiceService::class);
        $invoice = $service->create($this->buyer, [...$this->invoicePayload($order->lines()->sole(), '10', '16'), 'invoice_date' => now()->subDays(3)->toDateString()], true);
        $invoice = $service->post($invoice, User::factory()->withRole('accountant')->create());
        $this->travel(1)->days();

        $service->void($invoice->refresh(), User::factory()->withRole('accountant')->create(), 'Wrong price');

        $reversal = PurchaseJournalEntry::query()->where('source_id', $invoice->id)->where('memo', 'like', 'Void%')->orderBy('id')->firstOrFail();
        $fee = InventoryJournalEntry::query()->where('production_order_id', $production->id)->whereNull('stock_document_id')->orderByDesc('id')->firstOrFail();
        $this->assertSame(['5180', '1160'], [$fee->debit_account, $fee->credit_account]);
        $this->assertSame($reversal->entry_date->toDateString(), $fee->entry_date->toDateString());
    }

    // ------------------------------------------------------------------ helpers

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $header
     * @return array<string, mixed>
     */
    private function payload(array $extra = [], array $header = [], string $price = '15'): array
    {
        return [
            'supplier_id' => $this->contractor->id,
            'order_date' => now()->toDateString(),
            ...$header,
            'lines' => [[
                'line_type' => 'subcontract',
                'item_id' => $this->fg->id,
                'qty' => '10',
                'uom_id' => $this->fg->base_uom_id,
                'unit_price' => $price,
                'vat_type' => 'vatable',
                ...$extra,
            ]],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     * @param  array<string, mixed>  $header
     */
    private function approvedOrder(array $extra = [], array $header = [], string $price = '15'): PurchaseOrder
    {
        $service = app(PurchaseOrderService::class);
        $order = $service->createDraft($this->buyer, $this->payload($extra, $header, $price));
        $service->submit($order, $this->buyer);
        $this->approveAll($order);

        return $order->refresh();
    }

    private function sentOrder(): PurchaseOrder
    {
        return app(PurchaseOrderService::class)->send($this->approvedOrder(), $this->buyer)->refresh();
    }

    private function fullyReceivedOrder(): PurchaseOrder
    {
        $order = $this->sentOrder();
        $this->sendAll($order);
        $this->receiveFg($order, '10');

        return $order->refresh();
    }

    private function approveAll(PurchaseOrder $order): void
    {
        $approvals = app(ApprovalService::class);

        while (($step = ApprovalStep::query()->where('document_id', $order->id)->where('status', ApprovalStepStatus::Waiting)->first()) !== null) {
            $role = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($order->refresh(), User::factory()->withRole($role)->create(), null, $step);
        }
    }

    /** @param  list<array{0: Item, 1: string}>  $lines */
    private function send(PurchaseOrder $order, array $lines): StockDocument
    {
        return app(SubcontractService::class)->sendComponents($order, $order->lines()->sole()->id, $this->admin, $this->lines($lines), now()->toDateString(), (string) Str::uuid());
    }

    /** @param  list<array{0: Item, 1: string}>  $lines */
    private function returnComponents(PurchaseOrder $order, array $lines): StockDocument
    {
        return app(SubcontractService::class)->returnComponents($order, $order->lines()->sole()->id, $this->admin, $this->lines($lines), now()->toDateString(), (string) Str::uuid());
    }

    private function sendAll(PurchaseOrder $order): void
    {
        $this->send($order, [[$this->rm1, '20'], [$this->rm2, '11']]);
    }

    private function receiveFg(PurchaseOrder $order, string $good, string $scrap = '0'): StockDocument
    {
        return app(SubcontractService::class)->receive($order, $order->lines()->sole()->id, $this->admin, ['good_qty' => $good, 'scrap_qty' => $scrap, 'date' => now()->toDateString()], (string) Str::uuid());
    }

    /**
     * @param  list<array{0: Item, 1: string}>  $lines
     * @return list<array{item_id: int, qty: string, uom_id: int}>
     */
    private function lines(array $lines): array
    {
        return array_map(fn (array $line): array => ['item_id' => $line[0]->id, 'qty' => $line[1], 'uom_id' => $line[0]->base_uom_id], $lines);
    }

    /**
     * @param  list<array{0: Item, 1: string}>  $lines
     * @return array<string, mixed>
     */
    private function componentsPayload(PurchaseOrderLine $line, array $lines): array
    {
        return [
            'purchase_order_line_id' => $line->id,
            'date' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
            'lines' => $this->lines($lines),
        ];
    }

    /** @return array<string, mixed> */
    private function receivePayload(PurchaseOrderLine $line, string $good, string $scrap = '0'): array
    {
        return [
            'purchase_order_line_id' => $line->id,
            'good_qty' => $good,
            'scrap_qty' => $scrap,
            'date' => now()->toDateString(),
            'idempotency_key' => (string) Str::uuid(),
        ];
    }

    /** @return array<string, mixed> */
    private function invoicePayload(PurchaseOrderLine $line, string $qty, string $price): array
    {
        return [
            'supplier_invoice_no' => 'ACME-'.Str::random(6),
            'invoice_date' => now()->toDateString(),
            'lines' => [['purchase_order_line_id' => $line->id, 'qty' => $qty, 'unit_price' => $price]],
        ];
    }

    private function postedInvoice(PurchaseOrder $order, string $price): SupplierInvoice
    {
        $service = app(SupplierInvoiceService::class);
        $invoice = $service->create($this->buyer, $this->invoicePayload($order->lines()->sole(), '10', $price), true);
        $this->assertSame('matched', $invoice->status->value);

        return $service->post($invoice, User::factory()->withRole('accountant')->create());
    }

    /** @return list<array{0: string, 1: string, 2: string}> journals of the order without a stock document (fee, fee differences, variance) */
    private function feeJournals(ProductionOrder $production): array
    {
        return InventoryJournalEntry::query()
            ->where('production_order_id', $production->id)
            ->whereNull('stock_document_id')
            ->orderBy('id')
            ->get()
            ->map(fn (InventoryJournalEntry $entry): array => [$entry->debit_account, $entry->credit_account, $entry->amount])
            ->values()->all();
    }

    /** @return array<string, mixed> */
    private function supplierInput(Supplier $supplier, bool $subcontractor): array
    {
        return [
            'code' => $supplier->code,
            'name' => $supplier->name,
            'vat_status' => $supplier->vat_status->value,
            'payment_terms_days' => $supplier->payment_terms_days,
            'currency' => $supplier->currency,
            'match_mode' => $supplier->match_mode->value,
            'default_line_type' => 'service',
            'is_preferred' => false,
            'is_subcontractor' => $subcontractor,
        ];
    }

    private function purchasingFeature(PurchasingFeature $feature, bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), $feature->value => $on];
        $settings->save();
    }
}
