<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchasingSetting;
use App\Models\SupplierInvoice;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\SupplierInvoiceService;
use Brick\Math\BigDecimal;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Tests\TestCase;

class SupplierInvoiceTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SupplierInvoiceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceFixtures();
    }

    public function test_a_buyer_records_an_invoice_from_a_po_that_matches_three_way(): void
    {
        $order = $this->sentOrder(received: ['12000', '20000']);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.invoices.create', ['orders' => [$order->id]]))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('purchasing/invoices/form')
                ->where('lines.0.qty', '12000')
                ->where('lines.1.qty', '20000')
                ->where('lines.0.po_price', '8.5'));

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.store'), $this->invoicePayload($order, [['12000', '8.50'], ['20000', '0.45']]))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $invoice = SupplierInvoice::query()->sole();
        $year = now()->year;

        $this->assertSame("SI-{$year}-0001", $invoice->number);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame(MatchMode::ThreeWay, $invoice->match_mode);
        $this->assertSame('111000.0000', $invoice->subtotal);
        $this->assertSame('13320.0000', $invoice->vat_amount);
        $this->assertSame('124320.0000', $invoice->total);
        $this->assertSame('1110.0000', $invoice->ewt_amount);
        $this->assertSame('123210.0000', $invoice->net_payable);
        $this->assertSame(now()->addDays(30)->toDateString(), $invoice->due_date->toDateString());
        $this->assertSame(['ok', 'ok'], $invoice->lines->map(fn ($line) => $line->match_status?->value)->all());
        $this->assertSame('WC158', $invoice->lines[0]->ewt_atc);
    }

    public function test_the_supplier_invoice_number_is_unique_per_supplier_until_voided(): void
    {
        $order = $this->sentOrder(received: ['12000', '0']);
        $first = $this->service()->create($this->buyer, $this->invoicePayload($order, [['6000', '8.50']], 'SI-88213'), true);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.store'), $this->invoicePayload($order, [['6000', '8.50']], 'si-88213'))
            ->assertSessionHasErrors(['supplier_invoice_no' => "Invoice si-88213 from {$this->supplier->name} is already recorded as {$first->number}."]);

        $this->service()->cancel($first, $this->buyer, 'Entered twice.');

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.store'), $this->invoicePayload($order, [['6000', '8.50']], 'SI-88213'))
            ->assertSessionHasNoErrors();
        $this->assertSame(2, SupplierInvoice::query()->count());
    }

    public function test_a_matched_invoice_still_posts_after_another_invoice_for_the_same_lines_is_entered(): void
    {
        $order = $this->sentOrder(received: ['12000', '0']);
        $a = $this->service()->create($this->buyer, $this->invoicePayload($order, [['12000', '8.50']]), true);
        $b = $this->service()->create($this->buyer, $this->invoicePayload($order, [['12000', '8.50']]), true);

        $this->assertSame(SupplierInvoiceStatus::Matched, $a->refresh()->status);
        $this->assertSame(SupplierInvoiceStatus::Exception, $b->refresh()->status);

        // B is not posted, so it has not used up any billable qty: A posts.
        $this->service()->post($a, $this->accountant);
        $this->assertSame(SupplierInvoiceStatus::Posted, $a->refresh()->status);
        $this->assertSame('12000.0000', $order->lines()->firstOrFail()->qty_invoiced);

        // B now has nothing left to bill: it cannot match or post.
        $this->service()->match($b, $this->buyer);
        $this->assertSame(SupplierInvoiceStatus::Exception, $b->refresh()->status);
        $this->expectException(DocumentStateException::class);
        $this->service()->post($b, $this->accountant);
    }

    public function test_lines_must_come_from_invoiceable_orders_of_one_supplier(): void
    {
        $order = $this->sentOrder(received: ['12000', '0']);
        $other = $this->sentOrder(received: ['100', '0'], supplier: $this->otherSupplier());
        $draft = $this->draftOrder();

        $payload = $this->invoicePayload($order, [['100', '8.50']]);
        $payload['lines'][] = ['purchase_order_line_id' => $other->lines[0]->id, 'qty' => '100', 'unit_price' => '8.50'];
        $payload['lines'][] = ['purchase_order_line_id' => $draft->lines[0]->id, 'qty' => '100', 'unit_price' => '8.50'];

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.store'), $payload)
            ->assertSessionHasErrors(['lines.1.purchase_order_line_id', 'lines.2.purchase_order_line_id']);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.store'), $this->invoicePayload($order, [['0', '8.50']]))
            ->assertSessionHasErrors(['lines' => 'Enter a quantity on at least one line.']);

        $this->assertSame(0, SupplierInvoice::query()->count());
    }

    public function test_posting_writes_a_balanced_journal_increments_qty_invoiced_and_bills_the_order(): void
    {
        $order = $this->sentOrder(received: ['18000', '20000']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50'], ['20000', '0.45']]), true);

        $this->actingAs($this->buyer)->post(route('purchasing.invoices.post', $invoice))->assertForbidden();
        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Posted, $invoice->status);
        $this->assertSame($this->accountant->id, $invoice->posted_by);

        $entries = PurchaseJournalEntry::query()->where('source_type', $invoice->getMorphClass())->where('source_id', $invoice->id)->get();
        $this->assertSame(['2110' => '162000.0000', '1410' => '19440.0000'], $this->debits($entries));
        $this->assertSame(['2100' => '181440.0000'], $this->credits($entries));
        $this->assertBalanced($entries);

        $order->refresh();
        $this->assertSame(['18000.0000', '20000.0000'], $order->lines->pluck('qty_invoiced')->all());
        $this->assertSame(PurchaseOrderStatus::Billed, $order->status);
    }

    public function test_a_partially_received_order_is_not_billed_and_foreign_currency_posts_in_pesos(): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::MultiCurrency->value => true];
        $settings->save();
        $order = $this->sentOrder(received: ['6000', '0'], currency: 'USD', fxRate: '56.25', prices: ['0.15', '0.01']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['6000', '0.152']]), true);

        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame('USD', $invoice->currency);
        $this->assertSame('56.250000', $invoice->fx_rate);

        $this->service()->post($invoice, $this->accountant);

        $entries = $invoice->journalEntries()->get();
        // 6000 × 0.152 = 912 USD net (PO price 0.15 → GRNI 900 USD); VAT 109.44; total 1,021.44 USD.
        $this->assertSame(['2110' => '50625.0000', '1410' => '6156.0000', '5180' => '675.0000'], $this->debits($entries));
        $this->assertSame(['2100' => '57456.0000'], $this->credits($entries));
        $this->assertBalanced($entries);
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);
    }

    public function test_voiding_a_posted_invoice_reverses_the_journal_and_unbills_the_order(): void
    {
        $order = $this->sentOrder(received: ['18000', '20000']);
        $order->status = PurchaseOrderStatus::Received;
        $order->save();
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50'], ['20000', '0.45']]), true);
        $this->service()->post($invoice, $this->accountant);
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);

        $this->actingAs($this->accountant)
            ->post(route('purchasing.invoices.void', $invoice), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->accountant)
            ->post(route('purchasing.invoices.void', $invoice), ['reason' => 'Wrong supplier invoice keyed.'])
            ->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Voided, $invoice->status);
        $this->assertSame('Wrong supplier invoice keyed.', $invoice->void_reason);

        $entries = $invoice->journalEntries()->get();
        $this->assertCount(4, $entries);
        $this->assertBalanced($entries);
        $net = [];

        foreach ($entries as $entry) {
            $net[$entry->debit_account] = BigDecimal::of($net[$entry->debit_account] ?? '0')->plus($entry->amount);
            $net[$entry->credit_account] = BigDecimal::of($net[$entry->credit_account] ?? '0')->minus($entry->amount);
        }

        foreach ($net as $account => $balance) {
            $this->assertTrue($balance->isZero(), "Account {$account} does not net to zero after the void.");
        }

        $order->refresh();
        $this->assertSame(['0.0000', '0.0000'], $order->lines->pluck('qty_invoiced')->all());
        $this->assertSame(PurchaseOrderStatus::Received, $order->status);

        $this->actingAs($this->accountant)
            ->post(route('purchasing.invoices.void', $invoice), ['reason' => 'Again'])
            ->assertSessionHasErrors('document');
    }

    public function test_two_way_invoices_match_without_a_receipt_and_only_matched_invoices_post(): void
    {
        $supplier = $this->otherSupplier(['match_mode' => MatchMode::TwoWay]);
        $order = $this->sentOrder(received: ['0', '0'], supplier: $supplier);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50']]), false);

        $this->assertSame(SupplierInvoiceStatus::Draft, $invoice->status);
        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertSessionHasErrors('document');

        $this->actingAs($this->buyer)->post(route('purchasing.invoices.match', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);

        $this->service()->post($invoice, $this->accountant);
        $this->assertSame(['2110' => '153000.0000', '1410' => '18360.0000'], $this->debits($invoice->journalEntries()->get()));
        // Not received yet, so not billed even though fully invoiced against the order.
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);
    }

    public function test_a_draft_can_be_edited_and_matching_reports_the_exception_type(): void
    {
        $order = $this->sentOrder(received: ['12000', '0']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['12000', '8.50']]), false);

        $this->actingAs($this->buyer)
            ->put(route('purchasing.invoices.update', $invoice), [...$this->invoicePayload($order, [['12000', '8.75'], ['5', '0.45']], $invoice->supplier_invoice_no), 'action' => 'match'])
            ->assertSessionHasNoErrors();

        $invoice->refresh();
        $this->assertSame(SupplierInvoiceStatus::Exception, $invoice->status);
        $this->assertSame(MatchStatus::NoReceipt, $invoice->exception_type);
        $this->assertSame(['price', 'no_receipt'], $invoice->lines->map(fn ($line) => $line->match_status?->value)->all());

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.cancel', $invoice), ['reason' => 'Supplier will re-issue.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(SupplierInvoiceStatus::Voided, $invoice->refresh()->status);
        $this->assertSame(0, PurchaseJournalEntry::query()->count());
    }

    private function service(): SupplierInvoiceService
    {
        return app(SupplierInvoiceService::class);
    }
}
