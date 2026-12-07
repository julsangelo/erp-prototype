<?php

namespace Tests\Feature\Purchasing;

use App\Models\DebitMemo;
use App\Models\PurchaseJournalEntry;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\DebitMemoService;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\Enums\InvoiceResolution;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class MatchingExceptionTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceFixtures();
    }

    public function test_the_exceptions_screen_lists_the_mockup_cases_with_the_three_way_table(): void
    {
        $price = $this->priceException();
        $this->service()->create($this->buyer, $this->invoicePayload($this->sentOrder(received: ['960', '0'], supplier: $this->otherSupplier(), prices: ['54', '0.45']), [['1000', '54']]), true);
        $service = $this->serviceOrder();
        $this->service()->create($this->buyer, $this->invoicePayload($service, [['1', '30000']]), true);

        $this->actingAs($this->finance)
            ->get(route('purchasing.exceptions.index', ['invoice' => $price->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/exceptions/index')
                ->where('total', 3)
                ->has('rows', 3)
                ->where('rows.0.exception_type', 'price')
                ->where('rows.0.detail', 'Glass bottle 320 ml ₱8.75 vs PO ₱8.50 (+2.9%, limit 1%)')
                ->where('rows.0.over_by', '3,000.00')
                ->where('rows.1.exception_type', 'qty')
                ->where('rows.1.detail', 'Billed 1,000 pcs, received 960 pcs')
                ->where('rows.1.over_by', '2,160.00')
                ->where('rows.2.exception_type', 'no_receipt')
                ->where('rows.2.detail', 'Service billed before anyone accepted it')
                ->where('selected.id', $price->id)
                ->where('selected.rule', '3-way, qty ±2%, price ±1% or ₱500.00')
                ->where('selected.rows.0.difference', null)
                ->where('selected.rows.1.invoice', '8.75')
                ->where('selected.rows.1.difference', '+0.25 × 12,000')
                ->where('selected.debit_memo_total', '3,360.00')
                ->where('selected.can.accept_difference', true));

        $this->actingAs($this->finance)
            ->get(route('purchasing.exceptions.index', ['type' => 'qty']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows', 1)->where('rows.0.exception_type', 'qty'));
    }

    public function test_prices_are_masked_without_prices_view(): void
    {
        $invoice = $this->priceException();
        $viewer = User::factory()->withRole('viewer')->create();

        $this->actingAs($viewer)
            ->get(route('purchasing.exceptions.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canViewPrices', false)
                ->where('rows.0.over_by', null)
                ->where('rows.0.total', null)
                ->where('rows.0.detail', 'Glass bottle 320 ml price differs from the PO (+2.9%, limit 1%)')
                ->where('selected.rows.1.po', null)
                ->where('selected.rows.1.difference', '+2.9%')
                ->where('selected.debit_memo_total', null));

        $this->actingAs($viewer)
            ->get(route('purchasing.invoices.show', $invoice))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('invoice.totals.total', null)
                ->where('invoice.lines.0.unit_price', null)
                ->where('invoice.lines.0.amount', null)
                ->where('invoice.journal', []));

        $this->actingAs($viewer)
            ->get(route('purchasing.invoices.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('invoices.data.0.total', null));
    }

    public function test_hold_and_credit_memo_request_keep_the_invoice_on_hold(): void
    {
        $invoice = $this->priceException();

        $this->actingAs($this->buyer)->post(route('purchasing.invoices.hold', $invoice), ['reason' => ''])->assertSessionHasErrors('reason');
        $this->actingAs($this->buyer)->post(route('purchasing.invoices.hold', $invoice), ['reason' => 'Checking with the supplier.'])->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::OnHold, $invoice->status);
        $this->assertSame('Checking with the supplier.', $invoice->hold_reason);

        $this->actingAs($this->buyer)->post(route('purchasing.invoices.request-credit-memo', $invoice))->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::OnHold, $invoice->status);
        $this->assertSame(InvoiceResolution::CreditMemoRequested, $invoice->resolution);

        // Still not matching: it stays on hold with the request.
        $this->actingAs($this->buyer)->post(route('purchasing.invoices.match', $invoice))->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::OnHold, $invoice->status);
        $this->assertSame(InvoiceResolution::CreditMemoRequested, $invoice->resolution);
        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertSessionHasErrors('document');
    }

    public function test_the_invoice_creator_cannot_accept_the_difference_but_another_override_holder_can(): void
    {
        $creatorWithOverride = User::factory()->admin()->create();
        $invoice = $this->service()->create($creatorWithOverride, $this->invoicePayload($this->sentOrder(received: ['12000', '0']), [['12000', '8.75']]), true);

        $this->actingAs($creatorWithOverride)->post(route('purchasing.invoices.accept-difference', $invoice))->assertForbidden();
        $this->actingAs($this->buyer)->post(route('purchasing.invoices.accept-difference', $invoice))->assertForbidden();
        $this->assertSame(SupplierInvoiceStatus::Exception, $invoice->refresh()->status);

        $this->actingAs($this->finance)->post(route('purchasing.invoices.accept-difference', $invoice))->assertSessionHasNoErrors();
        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame(InvoiceResolution::AcceptDifference, $invoice->resolution);
        $this->assertSame($this->finance->id, $invoice->resolved_by);
        $this->assertSame('3000.0000', $invoice->lines[0]->variance_amount);

        $this->service()->post($invoice, $this->accountant);
        $entries = $invoice->journalEntries()->get();
        $this->assertSame(['2110' => '102000.0000', '1410' => '12600.0000', '5180' => '3000.0000'], $this->debits($entries));
        $this->assertSame(['2100' => '117600.0000'], $this->credits($entries));
        $this->assertBalanced($entries);
    }

    public function test_pay_at_po_price_rewrites_the_lines_and_drafts_the_debit_memo(): void
    {
        $invoice = $this->priceException();

        $this->actingAs($this->buyer)->post(route('purchasing.invoices.debit-memo', $invoice))->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame(InvoiceResolution::DebitMemo, $invoice->resolution);
        $this->assertSame('8.500000', $invoice->lines[0]->unit_price);
        $this->assertSame('8.750000', $invoice->lines[0]->billed_unit_price);
        $this->assertSame('102000.0000', $invoice->subtotal);

        $memo = DebitMemo::query()->sole();
        $year = now()->year;
        $this->assertSame("DM-{$year}-0001", $memo->number);
        $this->assertSame($invoice->id, $memo->supplier_invoice_id);
        $this->assertSame(DebitMemoStatus::Draft, $memo->status);
        $this->assertSame('3000.0000', $memo->amount);
        $this->assertSame('360.0000', $memo->vat_amount);
        $this->assertSame('3360.0000', $memo->total);

        // Posted at the PO price: no price variance.
        $this->service()->post($invoice, $this->accountant);
        $this->assertSame(['2110' => '102000.0000', '1410' => '12240.0000'], $this->debits($invoice->journalEntries()->get()));

        // The invoice already excludes the over-billing, so the memo itself writes no journal.
        $this->actingAs($this->buyer)->post(route('purchasing.debit-memos.post', $memo))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('purchasing.debit-memos.post', $memo))->assertSessionHasNoErrors();
        $this->assertSame(DebitMemoStatus::Posted, $memo->refresh()->status);
        $this->assertSame(0, $memo->journalEntries()->count());

        $this->actingAs($this->buyer)->put(route('purchasing.invoices.update', $invoice), $this->invoicePayload($invoice->lines[0]->orderLine->order, [['12000', '8.50']]))->assertSessionHasErrors('document');
    }

    public function test_a_qty_exception_paid_at_po_qty_debits_the_excess(): void
    {
        $order = $this->sentOrder(received: ['960', '0'], prices: ['54', '0.45']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['1000', '54']]), true);
        $this->assertSame(MatchStatus::Qty, $invoice->exception_type);

        $memo = $this->service()->payAtPoPrice($invoice, $this->buyer);

        $this->assertSame('960.0000', $invoice->refresh()->lines[0]->qty);
        $this->assertSame('2160.0000', $memo->amount);
        $this->assertSame('2419.2000', $memo->total);
    }

    public function test_no_receipt_exceptions_cannot_be_accepted_and_clear_once_received(): void
    {
        $order = $this->serviceOrder();
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['1', '30000']]), true);
        $this->assertSame(MatchStatus::NoReceipt, $invoice->exception_type);

        $this->actingAs($this->finance)->post(route('purchasing.invoices.accept-difference', $invoice))->assertSessionHasErrors('document');
        $this->actingAs($this->buyer)->post(route('purchasing.invoices.debit-memo', $invoice))->assertSessionHasErrors('document');

        $line = $order->lines[0];
        $line->qty_received = '1';
        $line->save();

        $this->actingAs($this->buyer)->post(route('purchasing.invoices.match', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);
        $this->assertNull($invoice->exception_type);
    }

    public function test_a_debit_memo_for_returned_goods_posts_a_balanced_journal(): void
    {
        $return = new VendorReturn;
        $return->company_id = $this->supplier->company_id;
        $return->number = 'RTV-2026-0001';
        $return->supplier_id = $this->supplier->id;
        $return->purchase_order_id = $this->draftOrder($this->supplier)->id;
        $return->settlement = ReturnSettlement::DebitMemo;
        $return->status = VendorReturnStatus::Shipped;
        $return->reason = 'Returned damaged bottles.';
        $return->save();
        $memo = app(DebitMemoService::class)->createDraft($this->buyer, $this->supplier, [
            'amount' => '1000',
            'vat_amount' => '120',
            'currency' => 'PHP',
            'fx_rate' => '1',
            'reason' => 'Returned damaged bottles.',
        ], vendorReturnId: $return->id);

        app(DebitMemoService::class)->post($memo, $this->accountant);
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);

        $entries = PurchaseJournalEntry::query()->where('source_id', $memo->id)->where('source_type', $memo->getMorphClass())->get();
        $this->assertSame(['2100' => '1120.0000'], $this->debits($entries));
        $this->assertSame(['2110' => '1000.0000', '1410' => '120.0000'], $this->credits($entries));
        $this->assertBalanced($entries);

        $this->actingAs($this->accountant)
            ->get(route('purchasing.debit-memos.show', $memo))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/debit-memos/show')
                ->where('memo.total', '1,120.00')
                ->where('memo.source', 'Return to vendor')
                ->where('can.post', false)
                ->has('memo.journal', 2));

        $this->actingAs(User::factory()->withRole('viewer')->create())
            ->get(route('purchasing.debit-memos.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/debit-memos/index')
                ->where('memos.data.0.total', null));
    }

    private function priceException(): SupplierInvoice
    {
        $order = $this->sentOrder(received: ['12000', '0']);

        return $this->service()->create($this->buyer, $this->invoicePayload($order, [['12000', '8.75']], 'SI-88213'), true);
    }

    private function service(): SupplierInvoiceService
    {
        return app(SupplierInvoiceService::class);
    }
}
