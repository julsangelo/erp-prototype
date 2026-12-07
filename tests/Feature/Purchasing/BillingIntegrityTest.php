<?php

namespace Tests\Feature\Purchasing;

use App\Models\ApprovalStep;
use App\Models\DebitMemo;
use App\Models\Location;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\DebitMemoService;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Returns, invoices, debit memos, cancel/close and receipt reversals keeping each other honest: billable
 * qty is net of returns, GRNI clears at the PO rate, separation of duties on posting.
 */
class BillingIntegrityTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SupplierInvoiceFixtures;

    private User $clerk;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceFixtures();
        $this->clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->manager = User::factory()->withRole('inventory_manager')->create();
    }

    public function test_a_return_before_invoicing_lowers_what_can_be_billed_and_raises_no_memo(): void
    {
        $order = $this->receivedInFull();
        $return = $this->shippedReturn($order, '4000');

        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
        $this->assertSame(0, DebitMemo::query()->count());
        $bottle = $order->lines[0]->refresh();
        $this->assertSame('4000.0000', $bottle->qty_returned_credit);
        $this->assertSame('14000.0000', (string) $bottle->netReceived());

        $over = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50']]), true);
        $this->assertSame(SupplierInvoiceStatus::Exception, $over->status);
        $this->assertSame(MatchStatus::Qty, $over->exception_type);
        $this->service()->cancel($over, $this->buyer, 'Too many.');

        $fits = $this->service()->create($this->buyer, $this->invoicePayload($order, [['14000', '8.50'], ['20000', '0.45']]), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $fits->status);
        $this->service()->post($fits, $this->accountant);

        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);
        $entries = PurchaseJournalEntry::query()->where('source_type', $fits->getMorphClass())->where('source_id', $fits->id)->get();
        $this->assertSame('128000.0000', $this->debits($entries)['2110']);
        $this->assertBalanced($entries);
    }

    public function test_a_return_after_invoicing_raises_a_memo_for_the_invoiced_part_and_grni_nets_out(): void
    {
        $order = $this->receivedInFull();
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50'], ['20000', '0.45']]), true);
        $this->service()->post($invoice, $this->accountant);
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);

        $return = $this->shippedReturn($order, '4000');

        // 4,000 × 8.50 = 34,000 net, VAT 12% = 4,080.
        $memo = DebitMemo::query()->where('vendor_return_id', $return->id)->sole();
        $this->assertSame('34000.0000', $memo->amount);
        $this->assertSame('4080.0000', $memo->vat_amount);
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);

        $this->actingAs($this->accountant)->post(route('purchasing.debit-memos.post', $memo))->assertSessionHasNoErrors();
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);

        $entries = PurchaseJournalEntry::query()->where('source_type', $memo->getMorphClass())->where('source_id', $memo->id)->get();
        $this->assertSame(['2100' => '38080.0000'], $this->debits($entries));
        $this->assertSame(['2110' => '34000.0000', '1410' => '4080.0000'], $this->credits($entries));
        $this->assertBalanced($entries);

        // GRNI: the invoice cleared the whole receipt, the RV document brought the returned 34,000 back into
        // GRNI (Inventory journal), and the memo takes it out again.
        $invoiceEntries = PurchaseJournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->get();
        $this->assertSame('162000.0000', $this->debits($invoiceEntries)['2110']);
    }

    public function test_a_return_of_goods_not_invoiced_yet_needs_no_memo_even_when_part_is_invoiced(): void
    {
        $order = $this->receivedInFull();
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['10000', '8.50']]), true);
        $this->service()->post($invoice, $this->accountant);

        // 18,000 received, 10,000 invoiced, 4,000 returned: 14,000 still kept ≥ 10,000 invoiced.
        $return = $this->shippedReturn($order, '4000');

        $this->assertSame(0, DebitMemo::query()->count());
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
    }

    public function test_a_refund_return_raises_the_memo_for_the_invoiced_part_and_waits_for_the_refund(): void
    {
        $order = $this->receivedInFull();
        $this->service()->post($this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50']]), true), $this->accountant);

        $return = $this->shippedReturn($order, '1000', ReturnSettlement::Refund);

        $memo = DebitMemo::query()->where('vendor_return_id', $return->id)->sole();
        $this->assertSame('8500.0000', $memo->amount);
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);
        $this->actingAs($this->manager)->post(route('purchasing.returns.refunded', $return))->assertSessionHasNoErrors();
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
    }

    public function test_shipping_is_refused_while_an_unposted_invoice_would_bill_more_than_stays_received(): void
    {
        $order = $this->receivedInFull();
        $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50']]), true);
        $return = $this->approvedReturn($order, '4000');

        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasErrors('document');
        $this->assertSame(VendorReturnStatus::Approved, $return->refresh()->status);
        $this->assertSame('0.0000', $order->lines[0]->refresh()->qty_returned_credit);
    }

    public function test_shipping_rechecks_that_the_receipt_is_still_posted(): void
    {
        $order = $this->receivedInFull();
        $return = $this->approvedReturn($order, '4000');
        // The receipt is reversed behind the return's back (as if it had slipped past the reversal check).
        $document = StockDocument::query()->where('doc_type', 'receipt')->orderBy('id')->firstOrFail();
        $document->reversed_by_id = $document->id;
        $document->save();

        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasErrors('document');
        $this->assertSame(VendorReturnStatus::Approved, $return->refresh()->status);
    }

    public function test_a_receipt_cannot_be_reversed_while_a_return_is_pending_or_below_what_was_returned(): void
    {
        $order = $this->sentOrder([]);
        [$bottle] = $order->lines;
        $this->receive($order, [[$bottle, '100']])->assertSessionHasNoErrors();
        $document = StockDocument::query()->latest('id')->firstOrFail();
        $line = StockDocumentLine::query()->where('document_id', $document->id)->firstOrFail();

        $return = $this->approvedReturn($order, '40', $line);
        $this->reverse($document)->assertSessionHasErrors('document');
        $this->assertNull($document->refresh()->reversed_by_id);

        // Once shipped (debit memo, nothing invoiced → settled) the reversal would take back goods already gone.
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();
        $this->reverse($document)->assertSessionHasErrors('lines.0.qty');
        $this->assertNull($document->refresh()->reversed_by_id);
        $this->assertSame('100.0000', $bottle->refresh()->qty_received);
    }

    public function test_grni_clears_at_the_po_rate_and_the_rate_difference_goes_to_ppv(): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::MultiCurrency->value => true];
        $settings->save();
        $order = $this->sentOrder(received: ['1000', '0'], currency: 'USD', fxRate: '56', prices: ['1.00', '0.01']);
        $payload = $this->invoicePayload($order, [['1000', '1.00']]);
        $payload['fx_rate'] = '60';
        $invoice = $this->service()->create($this->buyer, $payload, true);
        $this->service()->post($invoice, $this->accountant);

        $entries = PurchaseJournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->get();
        // 1,000 USD net: GRNI at 56 = 56,000; VAT 120 USD × 60 = 7,200; AP 1,120 × 60 = 67,200; PPV 4,000.
        $this->assertSame(['2110' => '56000.0000', '1410' => '7200.0000', '5180' => '4000.0000'], $this->debits($entries));
        $this->assertSame(['2100' => '67200.0000'], $this->credits($entries));
        $this->assertStringContainsString('exchange variance', (string) $entries->firstWhere('debit_account', '5180')?->memo);
        $this->assertBalanced($entries);
    }

    public function test_a_posted_or_pending_invoice_or_a_return_blocks_cancelling_the_order_and_pending_ones_block_closing(): void
    {
        $order = $this->sentOrder([]);
        $draft = $this->service()->create($this->buyer, $this->invoicePayload($order, [['10', '8.50']]), false);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.cancel', $order), ['reason' => 'No.'])->assertSessionHasErrors('document');
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $order), ['reason' => 'Done.'])->assertSessionHasErrors('document');
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);

        $this->service()->cancel($draft, $this->buyer, 'Keyed twice.');
        $this->actingAs($this->buyer)->post(route('purchasing.orders.cancel', $order), ['reason' => 'No.'])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Cancelled, $order->refresh()->status);
    }

    public function test_a_posted_invoice_does_not_block_closing_but_a_shipped_return_blocks_cancelling(): void
    {
        $order = $this->receivedInFull();
        $this->service()->post($this->service()->create($this->buyer, $this->invoicePayload($order, [['10000', '8.50']]), true), $this->accountant);
        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $order), ['reason' => 'Done.'])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Closed, $order->refresh()->status);

        $other = $this->sentOrder([]);
        $this->receive($other, [[$other->lines[0], '100']])->assertSessionHasNoErrors();
        $this->approvedReturn($other, '10');
        // The received order cannot be cancelled anyway; the return check is the explicit guard.
        $this->actingAs($this->buyer)->post(route('purchasing.orders.cancel', $other), ['reason' => 'No.'])->assertSessionHasErrors('document');
    }

    public function test_posting_is_refused_for_a_cancelled_order(): void
    {
        $order = $this->sentOrder(received: ['100', '0']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['100', '8.50']]), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $order->status = PurchaseOrderStatus::Cancelled;
        $order->save();

        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertSessionHasErrors('document');
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);
    }

    public function test_the_person_who_recorded_or_resolved_an_invoice_cannot_post_it(): void
    {
        $order = $this->sentOrder(received: ['100', '0']);
        $invoice = $this->service()->create($this->accountant, $this->invoicePayload($order, [['100', '8.50']]), true);

        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertForbidden();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);

        $other = $this->sentOrder(received: ['100', '0']);
        $exception = $this->service()->create($this->buyer, $this->invoicePayload($other, [['100', '40.00']]), true);
        $this->assertSame(SupplierInvoiceStatus::Exception, $exception->status);
        $this->actingAs($this->finance)->post(route('purchasing.invoices.accept-difference', $exception))->assertSessionHasNoErrors();

        $this->actingAs($this->finance)->post(route('purchasing.invoices.post', $exception))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $exception))->assertSessionHasNoErrors();
        $this->assertSame(SupplierInvoiceStatus::Posted, $exception->refresh()->status);
    }

    public function test_the_creator_of_a_debit_memo_cannot_post_it(): void
    {
        $order = $this->sentOrder(received: ['100', '0']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['100', '40.00']]), true);
        $memo = $this->service()->payAtPoPrice($invoice, $this->accountant);

        $this->actingAs($this->accountant)->post(route('purchasing.debit-memos.post', $memo))->assertForbidden();
        $this->assertSame(DebitMemoStatus::Draft, $memo->refresh()->status);

        try {
            app(DebitMemoService::class)->post($memo, $this->accountant);
            $this->fail('The creator posted the memo.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(DebitMemoService::SOD_MESSAGE, $exception->getMessage());
        }

        $this->actingAs(User::factory()->withRole('accountant')->create())->post(route('purchasing.debit-memos.post', $memo))->assertSessionHasNoErrors();
        $this->assertSame(DebitMemoStatus::Posted, $memo->refresh()->status);
    }

    public function test_posting_re_runs_the_match_against_todays_receipts(): void
    {
        $order = $this->sentOrder([]);
        [$bottle] = $order->lines;
        $this->receive($order, [[$bottle, '100']])->assertSessionHasNoErrors();
        $document = StockDocument::query()->latest('id')->firstOrFail();
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['100', '8.50']]), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);

        $this->reverse($document)->assertSessionHasNoErrors();

        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertSessionHasErrors('document');
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);
        $this->assertSame('0.0000', $bottle->refresh()->qty_invoiced);
        $this->assertSame(0, PurchaseJournalEntry::query()->where('source_id', $invoice->id)->where('source_type', $invoice->getMorphClass())->count());
    }

    public function test_the_over_billing_reason_carries_no_prices_and_old_reasons_are_masked_without_the_price_key(): void
    {
        $order = $this->sentOrder(received: ['100', '0']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['100', '40.00']]), true);
        $memo = $this->service()->payAtPoPrice($invoice, $this->accountant);

        // The random supplier invoice no. may contain digits; check the reason without it.
        $reason = str_replace($invoice->supplier_invoice_no, '', $memo->reason);
        $this->assertStringNotContainsString('40', $reason);
        $this->assertStringNotContainsString('8.5', $reason);
        $this->assertStringContainsString('billed above the PO price or qty', $memo->reason);

        // A reason written before the fix spelled the prices out.
        $memo->reason = 'Over-billing on supplier invoice X (SI-1): line 1: 100 @ 12 → 100 @ 8.5.';
        $memo->save();

        $viewer = User::factory()->withRole('viewer')->create();
        $this->actingAs($viewer)
            ->get(route('purchasing.debit-memos.show', $memo))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memo.reason', 'Over-billing on supplier invoice X (SI-1): line 1: billed above the PO price or qty'));
        $this->actingAs($this->finance)
            ->get(route('purchasing.debit-memos.show', $memo))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('memo.reason', 'Over-billing on supplier invoice X (SI-1): line 1: 100 @ 12 → 100 @ 8.5.'));
    }

    private function receivedInFull(): PurchaseOrder
    {
        $order = $this->sentOrder([]);
        $this->receive($order, [[$order->lines[0], '18000'], [$order->lines[1], '20000']])->assertSessionHasNoErrors();

        return $order->refresh();
    }

    private function approvedReturn(PurchaseOrder $order, string $qty, ?StockDocumentLine $line = null, ReturnSettlement $settlement = ReturnSettlement::DebitMemo): VendorReturn
    {
        $line ??= StockDocumentLine::query()->where('purchase_order_line_id', $order->lines[0]->id)->firstOrFail();
        $location = Location::query()->where('code', 'MAIN/RCV')->firstOrFail();
        $this->actingAs($this->buyer)->post(route('purchasing.returns.store', $order), [
            'settlement' => $settlement->value,
            'reason' => 'Failed QC.',
            'lines' => [['stock_document_line_id' => $line->id, 'qty' => $qty, 'from_location_id' => $location->id]],
        ])->assertSessionHasNoErrors();
        $return = VendorReturn::query()->latest('id')->firstOrFail();
        $this->actingAs($this->buyer)->post(route('purchasing.returns.submit', $return))->assertSessionHasNoErrors();
        $step = ApprovalStep::query()->where('document_id', $return->id)->sole();
        $this->actingAs($this->manager)->post(route('purchasing.approvals.approve', $step))->assertSessionHasNoErrors();

        return $return->refresh();
    }

    private function shippedReturn(PurchaseOrder $order, string $qty, ReturnSettlement $settlement = ReturnSettlement::DebitMemo): VendorReturn
    {
        $return = $this->approvedReturn($order, $qty, null, $settlement);
        $this->actingAs($this->manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        return $return->refresh();
    }

    /** @param list<array{0: PurchaseOrderLine, 1: string}> $rows */
    private function receive(PurchaseOrder $order, array $rows): TestResponse
    {
        $location = Location::query()->where('code', 'MAIN/RCV')->firstOrFail();

        return $this->actingAs($this->clerk)->post(route('purchasing.orders.receive.store', $order), [
            'posting_date' => now()->toDateString(),
            'post' => true,
            'idempotency_key' => (string) Str::uuid(),
            'lines' => array_map(fn (array $row): array => [
                'purchase_order_line_id' => $row[0]->id,
                'qty' => $row[1],
                'uom_id' => $row[0]->uom_id,
                'to_location_id' => $location->id,
            ], $rows),
        ]);
    }

    private function reverse(StockDocument $document): TestResponse
    {
        return $this->actingAs($this->clerk)->post(route('inventory.documents.reverse', $document), ['idempotency_key' => (string) Str::uuid()]);
    }

    private function service(): SupplierInvoiceService
    {
        return app(SupplierInvoiceService::class);
    }
}
