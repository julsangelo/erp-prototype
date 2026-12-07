<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\InventoryBootstrapper;
use App\Models\ActivityLog;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\Location;
use App\Models\Permission;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Uom;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\ReceivingService;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class VendorReturnFlowTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private User $otherBuyer;

    private User $manager;

    private Supplier $supplier;

    private Item $bottle;

    private Location $receiving;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->otherBuyer = User::factory()->withRole('buyer')->create();
        $this->manager = User::factory()->withRole('inventory_manager')->create();
        $this->supplier = Supplier::factory()->create(['name' => 'Davao Fruits Corp']);
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml', 'is_purchasable' => true]);
        $this->receiving = Location::query()->where('code', 'MAIN/RCV')->firstOrFail();
    }

    public function test_the_return_qty_is_capped_by_what_the_receipt_line_received_less_other_returns(): void
    {
        [$order, $line] = $this->receivedOrder();

        $first = $this->createReturn($order, $line, '60');
        $this->actingAs($this->buyer)
            ->post(route('purchasing.returns.store', $order), $this->payload($line, '50'))
            ->assertSessionHasErrors('lines.0.qty');
        $this->assertSame(1, VendorReturn::query()->count());

        $second = $this->createReturn($order, $line, '40');
        $this->actingAs($this->buyer)
            ->post(route('purchasing.returns.store', $order), $this->payload($line, '1'))
            ->assertSessionHasErrors('lines.0.qty');

        // A cancelled return gives its qty back.
        $this->actingAs($this->buyer)->post(route('purchasing.returns.cancel', $first), ['reason' => 'Changed my mind.'])->assertSessionHasNoErrors();
        $this->assertSame(VendorReturnStatus::Cancelled, $first->refresh()->status);
        $this->createReturn($order, $line, '60');
        $this->assertSame(3, VendorReturn::query()->count());
        $this->assertSame(VendorReturnStatus::Draft, $second->refresh()->status);
        $this->assertMatchesRegularExpression('/^RTV-\d{4}-0001$/', $first->number);
    }

    public function test_only_posted_po_linked_receipts_can_be_returned(): void
    {
        $order = $this->sentOrder();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.returns.create', $order))
            ->assertRedirect(route('purchasing.orders.show', $order));

        $draft = $this->receive($order, post: false);
        $this->assertSame(DocumentStatus::Draft, $draft->status);
        $this->actingAs($this->buyer)
            ->get(route('purchasing.returns.create', $order))
            ->assertRedirect(route('purchasing.orders.show', $order));
    }

    public function test_approval_blocks_the_creator_and_the_submitter_and_shows_in_the_inbox(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '10');

        $this->actingAs($this->otherBuyer)->post(route('purchasing.returns.submit', $return))->assertSessionHasNoErrors();
        $return->refresh();
        $this->assertSame(VendorReturnStatus::ForApproval, $return->status);
        $this->assertSame($this->otherBuyer->id, $return->submitted_by);
        $step = ApprovalStep::query()->where('document_id', $return->id)->sole();

        // 10 × 8.50 + 12% VAT = 95.20.
        $this->assertSame('95.2000', $return->approvalAmount());

        $this->actingAs($this->buyer)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->actingAs($this->otherBuyer)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->assertSame(VendorReturnStatus::ForApproval, $return->refresh()->status);

        $this->actingAs($this->manager)
            ->get(route('purchasing.approvals.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('items.0.document_type', 'vendor_return')
                ->where('items.0.label', $return->number.' · Davao Fruits Corp')
                ->where('items.0.amount', null)
                ->where('tabs.3.value', 'vendor_return'));

        $this->actingAs($this->manager)->post(route('purchasing.approvals.approve', $step))->assertSessionHasNoErrors();
        $this->assertSame(VendorReturnStatus::Approved, $return->refresh()->status);
        $this->assertNotNull($return->approved_at);
    }

    public function test_a_rejected_return_goes_back_to_draft(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '10');
        $this->actingAs($this->buyer)->post(route('purchasing.returns.submit', $return))->assertSessionHasNoErrors();
        $step = ApprovalStep::query()->where('document_id', $return->id)->sole();

        $this->actingAs($this->manager)
            ->post(route('purchasing.approvals.reject', $step), ['comment' => 'Not our fault.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(VendorReturnStatus::Draft, $return->refresh()->status);
    }

    public function test_shipping_posts_the_rv_document_moves_stock_and_leaves_the_receipt_qty_alone(): void
    {
        [$order, $line] = $this->receivedOrder();
        $orderLine = $order->lines()->firstOrFail();
        $this->invoiceAndPost($order);
        $return = $this->approvedReturn($order, $line, '60', ReturnSettlement::DebitMemo);

        $this->actingAs($this->manager)
            ->post(route('purchasing.returns.ship', $return))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchasing.returns.show', $return));

        $return->refresh();
        $document = StockDocument::query()->findOrFail($return->stock_document_id);
        $this->assertSame(DocumentType::VendorReturn, $document->doc_type);
        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame($return->getMorphClass(), $document->source_type);
        $this->assertSame($return->id, $document->source_id);
        $this->assertSame($return->number, $document->reference);

        $documentLine = StockDocumentLine::query()->where('document_id', $document->id)->sole();
        $this->assertSame($orderLine->id, (int) $documentLine->getAttribute('purchase_order_line_id'));
        $this->assertSame('60.0000', $documentLine->qty);
        $move = StockMove::query()->where('document_id', $document->id)->sole();
        $this->assertSame($this->receiving->id, $move->from_location_id);
        $this->assertSame('60.0000', $move->qty_base);

        $orderLine->refresh();
        $this->assertSame('60.0000', $orderLine->qty_returned);
        // The posted RV document is not a receipt: received qty is untouched (the order stays billed: nothing more to bill).
        $this->assertSame('100.0000', $orderLine->qty_received);
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);
        $this->assertSame(VendorReturnStatus::Shipped, $return->status);
        $this->assertNotNull($return->shipped_at);
        $this->assertTrue(ActivityLog::query()->where('event', 'vendor_return.shipped')->where('subject_id', $return->id)->exists());

        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasErrors('document');
        $this->assertSame('60.0000', $orderLine->refresh()->qty_returned);
    }

    public function test_shipping_needs_the_approval_and_the_post_permission(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '5');

        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasErrors('document');
        $this->assertNull($return->refresh()->stock_document_id);

        $return->status = VendorReturnStatus::Approved;
        $return->save();
        $role = Role::create(['key' => 'returns_only', 'name' => 'Returns only', 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->where('key', 'purchasing.returns.manage')->pluck('id')->all());
        $this->actingAs(User::factory()->create(['role_id' => $role->id]))
            ->post(route('purchasing.returns.ship', $return))
            ->assertForbidden();
        $this->assertSame(VendorReturnStatus::Approved, $return->refresh()->status);
    }

    public function test_debit_memo_settlement_raises_a_draft_with_vat_and_posting_it_settles_the_return(): void
    {
        [$order, $line] = $this->receivedOrder();
        $this->invoiceAndPost($order);
        $return = $this->approvedReturn($order, $line, '60', ReturnSettlement::DebitMemo);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        // 60 × 8.50 = 510.00, VAT 12% = 61.20.
        $memo = DebitMemo::query()->where('vendor_return_id', $return->id)->sole();
        $this->assertSame(DebitMemoStatus::Draft, $memo->status);
        $this->assertSame('510.0000', $memo->amount);
        $this->assertSame('61.2000', $memo->vat_amount);
        $this->assertSame('571.2000', $memo->total);
        $this->assertSame($this->supplier->id, $memo->supplier_id);
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);

        $this->actingAs(User::factory()->withRole('accountant')->create())
            ->post(route('purchasing.debit-memos.post', $memo))
            ->assertSessionHasNoErrors();

        $this->assertSame(DebitMemoStatus::Posted, $memo->refresh()->status);
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
        $this->assertNotNull($return->settled_at);

        $entries = PurchaseJournalEntry::query()->where('source_id', $memo->id)->where('source_type', $memo->getMorphClass())->get();
        $this->assertSame(2, $entries->count());
        $this->assertSame('510.0000', (string) $entries->firstWhere('credit_account', '2110')?->amount);
        $this->assertSame('61.2000', (string) $entries->firstWhere('credit_account', '1410')?->amount);
        $this->assertTrue($entries->every(fn (PurchaseJournalEntry $entry): bool => $entry->debit_account === '2100'));
    }

    public function test_the_invoiced_part_is_priced_per_return_unit_when_the_po_unit_differs(): void
    {
        // PO in boxes of 12 at 102.00 a box (8.50 a piece); received and returned in pieces.
        $box = Uom::factory()->sameCategoryAs(Uom::query()->findOrFail($this->bottle->base_uom_id), '1')->create(['symbol' => 'box', 'rounding_precision' => 0]);
        ItemUomConversion::query()->create([
            'company_id' => $this->bottle->company_id, 'item_id' => $this->bottle->id, 'uom_id' => $box->id,
            'factor_to_base' => '12', 'is_purchase' => true, 'is_sales' => false,
        ]);
        $order = $this->sentOrder([
            ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '10', 'uom_id' => $box->id, 'unit_price' => '102', 'vat_type' => 'exempt'],
        ]);
        $this->receive($order, qty: '120');
        $orderLine = $order->lines()->firstOrFail();
        $this->assertSame('10.0000', $orderLine->refresh()->qty_received);
        $line = StockDocumentLine::query()->where('purchase_order_line_id', $orderLine->id)->firstOrFail();
        $this->invoiceAndPost($order);

        // 60 pieces = 5 boxes, all of them already billed: the memo claims 60 × 8.50, not 5 × 8.50.
        $return = $this->approvedReturn($order, $line, '60', ReturnSettlement::DebitMemo);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        $memo = DebitMemo::query()->where('vendor_return_id', $return->id)->sole();
        $this->assertSame('510.0000', $memo->amount);
        $this->assertSame('510.0000', $memo->total);
    }

    public function test_a_posted_invoice_cannot_be_voided_while_a_vendor_return_memo_stands_on_its_lines(): void
    {
        [$order, $line] = $this->receivedOrder();
        $invoice = $this->invoiceAndPost($order);
        $return = $this->approvedReturn($order, $line, '60', ReturnSettlement::DebitMemo);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();
        $memo = DebitMemo::query()->where('vendor_return_id', $return->id)->sole();
        $this->assertNull($memo->supplier_invoice_id);

        try {
            app(SupplierInvoiceService::class)->void($invoice, User::factory()->withRole('accountant')->create(), 'Keyed wrong.');
            $this->fail('The invoice was voided.');
        } catch (DocumentStateException $e) {
            $this->assertSame('reason', $e->field());
            $this->assertStringContainsString($memo->number, $e->getMessage());
        }

        $this->assertSame(SupplierInvoiceStatus::Posted, $invoice->refresh()->status);

        // Once the memo is cancelled the void goes through.
        $memo->status = DebitMemoStatus::Cancelled;
        $memo->save();
        app(SupplierInvoiceService::class)->void($invoice, User::factory()->withRole('accountant')->create(), 'Keyed wrong.');
        $this->assertSame(SupplierInvoiceStatus::Voided, $invoice->refresh()->status);
    }

    public function test_the_debit_memo_has_no_vat_for_exempt_lines(): void
    {
        [$order, $line] = $this->receivedOrder([
            ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'exempt'],
        ]);
        $this->invoiceAndPost($order);
        $return = $this->approvedReturn($order, $line, '10', ReturnSettlement::DebitMemo);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        $memo = DebitMemo::query()->where('vendor_return_id', $return->id)->sole();
        $this->assertSame('85.0000', $memo->amount);
        $this->assertSame('0.0000', $memo->vat_amount);
        $this->assertSame('85.0000', $memo->total);
    }

    public function test_replacement_reopens_the_qty_and_stays_shipped_until_the_replacement_is_received(): void
    {
        [$order, $line] = $this->receivedOrder();
        $orderLine = $order->lines()->firstOrFail();
        $return = $this->approvedReturn($order, $line, '40', ReturnSettlement::Replacement);

        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        $orderLine->refresh();
        $this->assertSame('60.0000', $orderLine->qty_received);
        $this->assertSame('40.0000', $orderLine->qty_returned);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
        $this->assertSame('40.0000', $return->lines()->sole()->qty_reopened);
        $this->assertSame(0, DebitMemo::query()->count());

        // The reopened qty can be received again, and the order is complete once it is: that settles the return.
        $this->receive($order, qty: '40');
        $this->assertSame('100.0000', $orderLine->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
        $this->assertTrue(ActivityLog::query()->where('event', 'vendor_return.settled')->where('subject_id', $return->id)->where('description', 'like', '%replacement received%')->exists());
    }

    public function test_a_partial_replacement_receipt_leaves_the_return_shipped(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->approvedReturn($order, $line, '40', ReturnSettlement::Replacement);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        $this->receive($order, qty: '25');

        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
        $this->assertSame('25.0000', $return->lines()->sole()->qty_replaced);

        $this->receive($order, qty: '15');

        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
    }

    public function test_two_replacement_returns_settle_oldest_first(): void
    {
        [$order, $line] = $this->receivedOrder();
        $first = $this->approvedReturn($order, $line, '40', ReturnSettlement::Replacement);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $first))->assertSessionHasNoErrors();
        $second = $this->approvedReturn($order, $line, '30', ReturnSettlement::Replacement);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $second))->assertSessionHasNoErrors();

        // 45 covers the first return (40) and part of the second (5 of 30).
        $this->receive($order, qty: '45');
        $this->assertSame(VendorReturnStatus::Settled, $first->refresh()->status);
        $this->assertSame(VendorReturnStatus::Shipped, $second->refresh()->status);
        $this->assertSame('5.0000', $second->lines()->sole()->qty_replaced);

        $this->receive($order, qty: '25');
        $this->assertSame(VendorReturnStatus::Settled, $second->refresh()->status);
    }

    public function test_refund_is_settled_by_marking_it_refunded(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->approvedReturn($order, $line, '20', ReturnSettlement::Refund);

        $this->actingAs($this->manager)->post(route('purchasing.returns.refunded', $return))->assertSessionHasErrors('document');
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
        $this->assertSame(0, DebitMemo::query()->count());

        $this->actingAs($this->manager)->post(route('purchasing.returns.refunded', $return))->assertSessionHasNoErrors();
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
    }

    public function test_only_a_refund_return_can_be_marked_refunded(): void
    {
        [$order, $line] = $this->receivedOrder();
        $this->invoiceAndPost($order);
        $return = $this->approvedReturn($order, $line, '20', ReturnSettlement::DebitMemo);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        $this->actingAs($this->manager)->post(route('purchasing.returns.refunded', $return))->assertSessionHasErrors('document');
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
    }

    public function test_cancel_needs_a_reason_and_works_only_before_shipping(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->approvedReturn($order, $line, '20', ReturnSettlement::Refund);

        $this->actingAs($this->buyer)->post(route('purchasing.returns.cancel', $return), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();
        $this->actingAs($this->buyer)->post(route('purchasing.returns.cancel', $return), ['reason' => 'Too late.'])->assertSessionHasErrors('document');
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
    }

    public function test_cancelling_a_return_waiting_for_approval_closes_its_step(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '10');
        $this->actingAs($this->buyer)->post(route('purchasing.returns.submit', $return))->assertSessionHasNoErrors();

        $this->actingAs($this->buyer)->post(route('purchasing.returns.cancel', $return), ['reason' => 'Raised twice.'])->assertSessionHasNoErrors();

        $this->assertSame(VendorReturnStatus::Cancelled, $return->refresh()->status);
        $this->assertSame('skipped', ApprovalStep::query()->where('document_id', $return->id)->sole()->status->value);
    }

    public function test_the_order_page_offers_the_return_button_and_lists_returns(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '10');

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('returns.enabled', true)
                ->where('returns.can_create', true)
                ->where('returns.items.0.number', $return->number));

        // Someone without the returns key does not get the button.
        $this->actingAs(User::factory()->withRole('viewer')->create())
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('returns.can_create', false));
    }

    public function test_the_screens_render_and_hide_money_without_the_prices_key(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '10');

        $this->actingAs($this->buyer)
            ->get(route('purchasing.returns.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/returns/index')
                ->where('canViewPrices', true)
                ->where('returns.data.0.total', '95.20')
                ->where('statusTabs.0.count', 1));
        $this->actingAs($this->buyer)
            ->get(route('purchasing.returns.create', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/returns/create')
                ->where('lines.0.available', '90')
                ->where('lines.0.unit_cost', '8.5000'));
        $this->actingAs($this->buyer)
            ->get(route('purchasing.returns.show', $return))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/returns/show')
                ->where('totals.total', '95.20')
                ->where('return.lines.0.amount', '85.00')
                ->where('can.submit', true));

        $role = Role::create(['key' => 'returns_no_prices', 'name' => 'Returns, no prices', 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('key', ['purchasing.returns.manage', 'purchasing.orders.view'])->pluck('id')->all());
        $this->actingAs(User::factory()->create(['role_id' => $role->id]))
            ->get(route('purchasing.returns.show', $return))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('totals', null)
                ->where('return.total', null)
                ->where('return.lines.0.unit_cost', null)
                ->where('return.lines.0.amount', null));
    }

    public function test_with_the_feature_off_the_routes_refuse_and_the_nav_flag_is_off(): void
    {
        [$order, $line] = $this->receivedOrder();
        $return = $this->createReturn($order, $line, '10');
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), 'vendor_returns' => false];
        $settings->save();

        $this->actingAs($this->buyer)->get(route('purchasing.returns.index'))->assertNotFound();
        $this->actingAs($this->buyer)->get(route('purchasing.returns.show', $return))->assertNotFound();
        $this->actingAs($this->buyer)->get(route('purchasing.returns.create', $order))->assertNotFound();
        $this->actingAs($this->buyer)->post(route('purchasing.returns.store', $order), $this->payload($line, '1'))->assertNotFound();
        $this->actingAs($this->buyer)->post(route('purchasing.returns.submit', $return))->assertNotFound();
        $this->assertSame(VendorReturnStatus::Draft, $return->refresh()->status);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('purchasing.features.vendor_returns', false)
                ->where('returns.enabled', false)
                ->where('returns.can_create', false));
    }

    public function test_users_without_the_returns_or_view_key_are_refused(): void
    {
        $this->actingAs(User::factory()->withRole('warehouse_clerk')->create())
            ->get(route('purchasing.returns.index'))
            ->assertForbidden();
    }

    /**
     * A sent order with a single stock line (default 100 bottles at 8.50, VAT) fully received and posted.
     *
     * @param  list<array<string, mixed>>|null  $lines
     * @return array{0: PurchaseOrder, 1: StockDocumentLine}
     */
    private function receivedOrder(?array $lines = null): array
    {
        $order = $this->sentOrder($lines);
        $this->receive($order);

        $line = StockDocumentLine::query()
            ->where('purchase_order_line_id', $order->lines()->value('id'))
            ->firstOrFail();

        return [$order->refresh(), $line];
    }

    /** Invoice everything received on the order's first line at the PO price and post it (as someone else). */
    private function invoiceAndPost(PurchaseOrder $order): SupplierInvoice
    {
        $orderLine = $order->lines()->firstOrFail();
        $invoices = app(SupplierInvoiceService::class);
        $invoice = $invoices->create($this->buyer, [
            'supplier_invoice_no' => 'INV-'.Str::random(6),
            'invoice_date' => now()->toDateString(),
            'lines' => [['purchase_order_line_id' => $orderLine->id, 'qty' => $orderLine->qty_received, 'unit_price' => $orderLine->unit_price]],
        ], true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);

        return $invoices->post($invoice, User::factory()->withRole('accountant')->create());
    }

    /** @param  list<array<string, mixed>>|null  $lines */
    private function sentOrder(?array $lines = null): PurchaseOrder
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => $lines ?? [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable'],
            ],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();

        return $order->refresh();
    }

    private function receive(PurchaseOrder $order, string $qty = '100', bool $post = true): StockDocument
    {
        /** @var PurchaseOrderLine $orderLine */
        $orderLine = $order->lines()->firstOrFail();

        return app(ReceivingService::class)->receiveGoods($order, $this->manager, [
            'posting_date' => now()->toDateString(),
            'lines' => [[
                'row' => 0,
                'purchase_order_line_id' => $orderLine->id,
                'qty' => $qty,
                'uom_id' => $this->bottle->base_uom_id,
                'to_location_id' => $this->receiving->id,
            ]],
        ], $post ? (string) Str::uuid() : null);
    }

    /** @return array<string, mixed> */
    private function payload(StockDocumentLine $line, string $qty, string $settlement = 'debit_memo'): array
    {
        return [
            'settlement' => $settlement,
            'reason' => 'Failed QC.',
            'lines' => [['stock_document_line_id' => $line->id, 'qty' => $qty, 'from_location_id' => $this->receiving->id]],
        ];
    }

    private function createReturn(PurchaseOrder $order, StockDocumentLine $line, string $qty, string $settlement = 'debit_memo'): VendorReturn
    {
        $this->actingAs($this->buyer)
            ->post(route('purchasing.returns.store', $order), $this->payload($line, $qty, $settlement))
            ->assertSessionHasNoErrors();

        return VendorReturn::query()->latest('id')->firstOrFail();
    }

    private function approvedReturn(PurchaseOrder $order, StockDocumentLine $line, string $qty, ReturnSettlement $settlement): VendorReturn
    {
        $return = $this->createReturn($order, $line, $qty, $settlement->value);
        $this->actingAs($this->buyer)->post(route('purchasing.returns.submit', $return))->assertSessionHasNoErrors();
        $step = ApprovalStep::query()->where('document_id', $return->id)->sole();
        $this->actingAs($this->manager)->post(route('purchasing.approvals.approve', $step))->assertSessionHasNoErrors();

        $this->assertSame(VendorReturnStatus::Approved, $return->refresh()->status);

        return $return;
    }
}
