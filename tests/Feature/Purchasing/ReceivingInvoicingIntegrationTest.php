<?php

namespace Tests\Feature\Purchasing;

use App\Models\DebitMemo;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\PurchaseOrderProgress;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\SupplierInvoiceService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Receiving and supplier invoicing working together: qty_received feeding the matcher, billed status in step
 * with receipts and invoices, debit memos following a voided invoice, and the VAT basis snapshot.
 */
class ReceivingInvoicingIntegrationTest extends TestCase
{
    use LazilyRefreshDatabase;
    use SupplierInvoiceFixtures;

    private User $clerk;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpInvoiceFixtures();
        $this->clerk = User::factory()->withRole('warehouse_clerk')->create();
    }

    public function test_receive_invoice_post_bill_then_void_the_invoice_before_the_receipt_can_be_reversed(): void
    {
        $order = $this->sentOrder([]);
        [$bottle, $label] = $order->lines;

        $this->receive($order, [[$bottle, '18000'], [$label, '20000']])->assertSessionHasNoErrors();
        $document = StockDocument::query()->latest('id')->firstOrFail();
        $this->assertSame(['18000.0000', '20000.0000'], $order->refresh()->lines->pluck('qty_received')->all());
        $this->assertSame(PurchaseOrderStatus::Received, $order->status);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.store'), $this->invoicePayload($order, [['18000', '8.50'], ['20000', '0.45']]))
            ->assertSessionHasNoErrors();
        $invoice = SupplierInvoice::query()->sole();
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);

        $this->actingAs($this->accountant)->post(route('purchasing.invoices.post', $invoice))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);

        // A billed order takes no further receipts.
        $this->receive($order, [[$bottle, '1']])->assertSessionHasErrors(['document' => "Purchase order {$order->number} is fully received and billed; void the supplier invoice to reopen it before receiving more."]);

        // The receipt cannot be reversed below what is invoiced.
        $this->reverse($document)->assertSessionHasErrors('lines.0.qty');
        $this->assertNull($document->refresh()->reversed_by_id);
        $this->assertSame('18000.0000', $bottle->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);

        // Voiding the invoice reopens the order to its received status; then the reversal goes through.
        $this->actingAs($this->accountant)
            ->post(route('purchasing.invoices.void', $invoice), ['reason' => 'Keyed twice.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);

        $this->reverse($document)->assertSessionHasNoErrors();
        $this->assertNotNull($document->refresh()->reversed_by_id);
        $this->assertSame(['0.0000', '0.0000'], $order->refresh()->lines->pluck('qty_received')->all());
        $this->assertSame(PurchaseOrderStatus::Sent, $order->status);
    }

    public function test_stock_non_stock_and_service_receipts_all_feed_the_three_way_match(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '10', 'vat_type' => 'vatable'],
                ['line_type' => 'non_stock', 'description' => 'Shrink film', 'expense_account' => '6150 Factory supplies', 'qty' => '10', 'uom_label' => 'rolls', 'unit_price' => '100', 'vat_type' => 'vatable'],
                ['line_type' => 'service', 'description' => 'Deep cleaning', 'expense_account' => '6420', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '1000', 'vat_type' => 'vatable'],
            ],
        ]);
        $order->forceFill(['status' => PurchaseOrderStatus::Sent])->save();
        [$stock, $nonStock, $service] = $order->refresh()->lines;
        $rows = [['40', '10'], ['4', '100'], ['0.5', '1000']];

        // Nothing received: every line is "no receipt".
        $draft = $this->service()->create($this->buyer, $this->invoicePayload($order, $rows), true);
        $this->assertSame(MatchStatus::NoReceipt, $draft->exception_type);
        $this->assertSame(['no_receipt', 'no_receipt', 'no_receipt'], $draft->lines->map(fn ($line) => $line->match_status?->value)->all());
        $this->service()->cancel($draft, $this->buyer, 'Re-check after receiving.');

        $this->receive($order, [[$stock, '40']])->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->post(route('purchasing.orders.deliveries.store', $order), [
            'purchase_order_line_id' => $nonStock->id, 'qty' => '4', 'received_at' => now()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->actingAs($this->clerk)->post(route('purchasing.orders.acceptances.store', $order), [
            'purchase_order_line_id' => $service->id, 'pct' => '50', 'accepted_at' => now()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame(['40.0000', '4.0000', '0.5000'], $order->refresh()->lines->pluck('qty_received')->all());

        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, $rows), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame(['ok', 'ok', 'ok'], $invoice->lines->map(fn ($line) => $line->match_status?->value)->all());

        // Billing more than was received is a qty exception.
        $over = $this->service()->create($this->buyer, $this->invoicePayload($order, [['41', '10']]), true);
        $this->assertSame(MatchStatus::Qty, $over->exception_type);
    }

    public function test_a_receipt_that_completes_a_fully_invoiced_two_way_order_bills_it(): void
    {
        $order = $this->sentOrder([]);
        // The invoice takes the supplier's matching mode, the order's billing check the order's.
        $this->supplier->forceFill(['match_mode' => MatchMode::TwoWay])->save();
        $order->forceFill(['match_mode' => MatchMode::TwoWay])->save();
        [$bottle, $label] = $order->lines;

        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50'], ['20000', '0.45']]), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->service()->post($invoice, $this->accountant);
        // Invoiced in full but nothing received yet: not billed.
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);

        $this->receive($order, [[$bottle, '18000']])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        $this->receive($order, [[$label, '20000']])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);
    }

    public function test_a_billed_order_whose_received_qty_drops_leaves_billed(): void
    {
        $order = $this->sentOrder(['18000', '20000']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['18000', '8.50'], ['20000', '0.45']]), true);
        $this->service()->post($invoice, $this->accountant);
        $this->assertSame(PurchaseOrderStatus::Billed, $order->refresh()->status);

        PurchaseOrderLine::query()->whereKey($order->lines[1]->id)->update(['qty_received' => '5000', 'qty_invoiced' => '0']);

        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, app(PurchaseOrderProgress::class)->refreshStatus($order->refresh()));
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);
    }

    public function test_voiding_an_invoice_cancels_its_draft_debit_memo(): void
    {
        [$order, $invoice, $memo] = $this->invoiceWithDebitMemo();

        $this->service()->cancel($invoice, $this->buyer, 'Supplier will re-issue.');

        $this->assertSame(SupplierInvoiceStatus::Voided, $invoice->refresh()->status);
        $this->assertSame(DebitMemoStatus::Cancelled, $memo->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);
    }

    public function test_voiding_a_posted_invoice_cancels_its_draft_debit_memo(): void
    {
        [, $invoice, $memo] = $this->invoiceWithDebitMemo();
        $this->service()->post($invoice, $this->accountant);

        $this->actingAs($this->accountant)
            ->post(route('purchasing.invoices.void', $invoice), ['reason' => 'Wrong PO.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(SupplierInvoiceStatus::Voided, $invoice->refresh()->status);
        $this->assertSame(DebitMemoStatus::Cancelled, $memo->refresh()->status);
        $this->actingAs($this->accountant)->post(route('purchasing.debit-memos.post', $memo))->assertSessionHasErrors('document');
    }

    public function test_a_posted_debit_memo_blocks_voiding_its_invoice(): void
    {
        [$order, $invoice, $memo] = $this->invoiceWithDebitMemo();
        $this->service()->post($invoice, $this->accountant);
        $this->actingAs($this->accountant)->post(route('purchasing.debit-memos.post', $memo))->assertSessionHasNoErrors();
        $entries = $invoice->journalEntries()->count();

        $this->actingAs($this->accountant)
            ->post(route('purchasing.invoices.void', $invoice), ['reason' => 'Wrong PO.'])
            ->assertSessionHasErrors('reason');

        $this->assertSame(SupplierInvoiceStatus::Posted, $invoice->refresh()->status);
        $this->assertSame(DebitMemoStatus::Posted, $memo->refresh()->status);
        $this->assertSame('960.0000', $order->refresh()->lines[0]->qty_invoiced);
        $this->assertSame($entries, $invoice->journalEntries()->count());
    }

    public function test_a_posted_debit_memo_also_blocks_cancelling_an_unposted_invoice(): void
    {
        [, $invoice, $memo] = $this->invoiceWithDebitMemo();
        $this->actingAs($this->accountant)->post(route('purchasing.debit-memos.post', $memo))->assertSessionHasNoErrors();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.invoices.cancel', $invoice), ['reason' => 'Changed my mind.'])
            ->assertSessionHasErrors('reason');

        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->refresh()->status);
    }

    public function test_the_order_page_lists_invoices_and_debit_memos_and_masks_amounts(): void
    {
        [$order, $invoice, $memo] = $this->invoiceWithDebitMemo();
        $this->service()->post($invoice, $this->accountant);

        $this->actingAs($this->accountant)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('billing.invoices', 1)
                ->where('billing.invoices.0.id', $invoice->id)
                ->where('billing.invoices.0.number', $invoice->number)
                ->where('billing.invoices.0.status', 'posted')
                ->where('billing.invoices.0.total', fn ($total) => is_string($total) && $total !== '')
                ->has('billing.debit_memos', 1)
                ->where('billing.debit_memos.0.number', $memo->number)
                ->where('billing.debit_memos.0.invoice_number', $invoice->number)
                ->where('billing.debit_memos.0.status', 'draft')
                ->where('billing.debit_memos.0.total', fn ($total) => is_string($total) && $total !== ''));

        $viewer = User::factory()->withRole('viewer')->create();
        $this->assertFalse($viewer->hasPermission('purchasing.prices.view'));

        $this->actingAs($viewer)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('billing.invoices.0.number', $invoice->number)
                ->where('billing.invoices.0.total', null)
                ->where('billing.debit_memos.0.number', $memo->number)
                ->where('billing.debit_memos.0.total', null));

        // An order nobody billed has empty lists.
        $other = $this->sentOrder([]);
        $this->actingAs($this->accountant)
            ->get(route('purchasing.orders.show', $other))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('billing.invoices', 0)->has('billing.debit_memos', 0));
    }

    public function test_a_vat_inclusive_order_is_received_and_invoiced_at_the_net_price_even_after_the_setting_changes(): void
    {
        $this->pricesIncludeVat(true);
        $order = $this->sentOrder([], prices: ['112', '0.56']);
        $this->assertTrue($order->prices_include_vat);
        $this->pricesIncludeVat(false);

        $this->receive($order, [[$order->lines[0], '100']])->assertSessionHasNoErrors();
        $this->assertSame('100.000000', StockDocumentLine::query()->latest('id')->firstOrFail()->unit_cost);

        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['100', '112']]), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);
        $this->assertSame('10000.0000', $invoice->subtotal);
        $this->assertSame('1200.0000', $invoice->vat_amount);
        $this->assertSame('11200.0000', $invoice->total);

        $this->service()->post($invoice, $this->accountant);
        $entries = $invoice->journalEntries()->get();
        // Receiving valued the goods at 100 × 100 = 10,000 net and the invoice clears exactly that: no variance.
        $this->assertSame(['2110' => '10000.0000', '1410' => '1200.0000'], $this->debits($entries));
        $this->assertSame(['2100' => '11200.0000'], $this->credits($entries));
        $this->assertBalanced($entries);
        $this->assertSame('0.0000', $invoice->lines[0]->refresh()->variance_amount);
    }

    public function test_a_vat_exclusive_order_keeps_its_price_when_the_setting_switches_to_inclusive(): void
    {
        $order = $this->sentOrder([], prices: ['100', '0.50']);
        $this->assertFalse($order->prices_include_vat);
        $this->pricesIncludeVat(true);

        $this->receive($order, [[$order->lines[0], '100']])->assertSessionHasNoErrors();
        $this->assertSame('100.000000', StockDocumentLine::query()->latest('id')->firstOrFail()->unit_cost);

        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['100', '100']]), true);
        $this->assertSame('10000.0000', $invoice->subtotal);
        $this->assertSame('1200.0000', $invoice->vat_amount);
        $this->assertSame('11200.0000', $invoice->total);
        $this->assertSame('100.000000000000', (string) $order->lines[0]->netUnitPrice());
    }

    public function test_a_draft_order_follows_the_setting_until_it_is_sent(): void
    {
        $order = $this->draftOrder();
        $this->assertFalse($order->prices_include_vat);

        $this->pricesIncludeVat(true);
        app(PurchaseOrderService::class)->updateDraft($order, $this->buyer, [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => [['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '10', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '112', 'vat_type' => 'vatable']],
        ]);

        $order->refresh();
        $this->assertTrue($order->prices_include_vat);
        $this->assertSame('1120.0000', $order->total);
        $this->assertSame('1000.0000', $order->subtotal);
    }

    /**
     * A 3-way order (960 bottles received) with a matched invoice for 1000 that was cut to the PO qty, which
     * raised a draft debit memo.
     *
     * @return array{PurchaseOrder, SupplierInvoice, DebitMemo}
     */
    private function invoiceWithDebitMemo(): array
    {
        $order = $this->sentOrder(['960', '0'], prices: ['54', '0.45']);
        $invoice = $this->service()->create($this->buyer, $this->invoicePayload($order, [['1000', '54']]), true);
        $this->assertSame(MatchStatus::Qty, $invoice->exception_type);
        $memo = $this->service()->payAtPoPrice($invoice, $this->buyer);
        $this->assertSame(DebitMemoStatus::Draft, $memo->status);

        return [$order, $invoice->refresh(), $memo];
    }

    private function pricesIncludeVat(bool $value): void
    {
        $settings = PurchasingSetting::current();
        $settings->prices_include_vat = $value;
        $settings->save();
    }

    /** @param list<array{PurchaseOrderLine, string}> $rows */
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
