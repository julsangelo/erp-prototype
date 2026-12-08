<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\InventoryBootstrapper;
use App\Models\Company;
use App\Models\DropshipConfirmation;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\PostingRequest;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\User;
use App\Models\VendorReturn;
use App\Purchasing\DropshipService;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseOrderSupplySource;
use App\Purchasing\SupplierInvoiceService;
use App\Purchasing\VendorReturnService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Drop-ship phase B: Confirm delivery posts a DS document (Dr drop-ship clearing / Cr GRNI at the PO price) and
 * raises delivered (received) qty; reversals, invoicing, the not-yet-billed list, customer returns and the toggle.
 */
class DropshipDeliveryTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private User $clerk;

    private User $accountant;

    private Supplier $supplier;

    private Item $bottle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        Storage::fake('local');
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->accountant = User::factory()->withRole('accountant')->create();
        $this->supplier = Supplier::factory()->create(['name' => 'Pacific Pack & Supply Inc.']);
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml', 'is_purchasable' => true]);
        $this->setFeature(PurchasingFeature::Dropship, true);
    }

    public function test_confirm_delivery_posts_a_ds_document_at_the_po_price_and_raises_delivered_qty(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $balances = StockBalance::query()->count();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('purchasing.orders.show', $order);

        $document = StockDocument::query()->where('doc_type', DocumentType::Dropship)->sole();
        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame('Mercado Foods Inc.', $document->partner_name);
        $this->assertSame($order->number, $document->reference);
        $this->assertSame(PurchaseOrder::class, $document->source_type);
        $this->assertSame(Location::system(LocationType::Supplier)->id, $document->from_location_id);
        $this->assertSame(Location::system(LocationType::Customer)->id, $document->to_location_id);

        $documentLine = StockDocumentLine::query()->where('document_id', $document->id)->sole();
        $this->assertSame('40.0000', $documentLine->qty);
        $this->assertSame('8.500000', $documentLine->unit_cost);
        $this->assertSame($line->id, (int) $documentLine->getAttribute('purchase_order_line_id'));

        $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->sole();
        $this->assertSame(['2115', '2110', '340.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);
        $this->assertSame($balances, StockBalance::query()->count(), 'A drop-ship delivery never touches our stock.');

        $this->assertSame('40.0000', $line->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        $confirmation = DropshipConfirmation::query()->sole();
        $this->assertSame($document->id, $confirmation->stock_document_id);
        $this->assertSame('Ana Lim', $confirmation->received_by_name);
        $this->assertSame('DR-5521', $confirmation->supplier_dr_no);
        $this->assertSame(now()->toDateString(), $confirmation->delivered_on->toDateString());
        $this->assertSame($this->clerk->id, $confirmation->created_by);
        $this->assertNull($confirmation->attachment_path);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.status_label', 'Partially delivered')
                ->where('steps.4.label', 'Partially delivered')
                ->where('steps.5.label', 'Delivered')
                ->where('receiving.dropship.confirmations.0.document.number', $document->number)
                ->where('receiving.dropship.confirmations.0.supplier_dr_no', 'DR-5521')
                ->where('receiving.dropship.confirmations.0.amount', '340.00'));

        // The rest of the order: delivered in full.
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '60']])->assertSessionHasNoErrors();
        $this->assertSame('100.0000', $line->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('orders.data.0.status_label', 'Delivered'));
    }

    public function test_the_unit_cost_is_the_net_price_times_the_fx_rate(): void
    {
        $order = $this->sentOrder(price: '11.20', currency: 'USD', fxRate: '56.5', pricesIncludeVat: true);
        $line = $order->lines()->firstOrFail();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']])->assertSessionHasNoErrors();

        // 11.20 incl. 12% VAT = 10.00 net × 56.5 = 565 per unit.
        $documentLine = StockDocumentLine::query()->where('purchase_order_line_id', $line->id)->sole();
        $this->assertSame('565.000000', $documentLine->unit_cost);
        $this->assertSame('5650.0000', InventoryJournalEntry::query()->where('stock_document_id', $documentLine->document_id)->sole()->amount);
    }

    public function test_a_delivery_over_the_tolerance_is_refused_and_nothing_posts(): void
    {
        $settings = InventorySetting::current();
        $settings->over_receipt_tolerance_pct = '5';
        $settings->save();
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '106']])
            ->assertSessionHasErrors(['lines.0.qty' => 'Delivered qty is 6% over the purchase order (tolerance 5%).']);

        $this->assertSame(0, StockDocument::query()->where('doc_type', DocumentType::Dropship)->count());
        $this->assertSame(0, DropshipConfirmation::query()->count());
        $this->assertSame('0.0000', $line->refresh()->qty_received);

        // Within the tolerance is fine, and the cumulative qty counts.
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '104']])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
        $this->actingAs($this->clerk)
            ->get(route('purchasing.orders.dropship.create', $order))
            ->assertRedirectToRoute('purchasing.orders.show', $order);
    }

    public function test_lot_tracked_items_need_the_supplier_lot_which_is_recorded_on_the_move(): void
    {
        $syrup = Item::factory()->lotTracked(expiry: true)->create(['sku' => 'RM-0100', 'is_purchasable' => true]);
        $order = $this->sentOrder(item: $syrup);
        $line = $order->lines()->firstOrFail();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '5']])
            ->assertSessionHasErrors(['lines.0.lot_no' => "Enter the supplier's lot number of RM-0100."]);
        $this->assertSame(0, DropshipConfirmation::query()->count());

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '5', 'lot_no' => 'SUP-LOT-7']])->assertSessionHasNoErrors();

        $move = StockMove::query()->whereHas('document', fn ($query) => $query->where('doc_type', DocumentType::Dropship))->sole();
        $this->assertNotNull($move->lot_id);
        $this->assertSame('SUP-LOT-7', $move->lot?->lot_no);
    }

    public function test_the_proof_of_delivery_photo_is_stored_privately_and_shown_to_viewers_only(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['photo' => UploadedFile::fake()->create('dr.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('photo');

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['photo' => UploadedFile::fake()->image('dr.jpg', 640, 480)])
            ->assertSessionHasNoErrors();

        $confirmation = DropshipConfirmation::query()->sole();
        $this->assertNotNull($confirmation->attachment_path);
        $this->assertStringStartsWith('dropship/'.$order->company_id.'/', (string) $confirmation->attachment_path);
        Storage::disk('local')->assertExists((string) $confirmation->attachment_path);

        $this->actingAs($this->buyer)->get(route('purchasing.dropship.photo', $confirmation))->assertOk();
        $this->actingAs($this->clerk)->get(route('purchasing.dropship.photo', $confirmation))->assertForbidden();
    }

    public function test_a_double_submit_with_the_same_key_posts_once(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $key = (string) Str::uuid();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']], ['idempotency_key' => $key])->assertSessionHasNoErrors();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']], ['idempotency_key' => $key])->assertSessionHasNoErrors();

        $this->assertSame(1, DropshipConfirmation::query()->count());
        $this->assertSame(1, StockDocument::query()->where('doc_type', DocumentType::Dropship)->count());
        $this->assertSame('40.0000', $line->refresh()->qty_received);
    }

    public function test_the_delivery_date_follows_the_posting_date_rules(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '1']], ['delivered_on' => now()->addDay()->toDateString()])
            ->assertSessionHasErrors(['delivered_on' => 'The posting date cannot be in the future.']);

        $settings = InventorySetting::current();
        $settings->stock_frozen_until = now()->subDays(3)->toDateString();
        $settings->save();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '1']], ['delivered_on' => now()->subDays(5)->toDateString()])
            ->assertSessionHasErrors('delivered_on');
        $this->assertSame(0, DropshipConfirmation::query()->count());

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '1']], ['delivered_on' => now()->subDay()->toDateString()])->assertSessionHasNoErrors();
        $this->assertSame(now()->subDay()->toDateString(), StockDocument::query()->where('doc_type', DocumentType::Dropship)->sole()->posting_date->toDateString());
    }

    public function test_receive_goods_and_confirm_delivery_each_stay_on_their_own_kind_of_order(): void
    {
        $dropship = $this->sentOrder();
        $dropshipLine = $dropship->lines()->firstOrFail();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $dropship))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('receiving.can.receive', false)
                ->where('receiving.dropship.can_confirm', false));
        $manager = User::factory()->withRole('inventory_manager')->create();
        $this->actingAs($manager)
            ->get(route('purchasing.orders.show', $dropship))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('receiving.can.receive', false)
                ->where('receiving.dropship.can_confirm', true));

        $this->actingAs($this->clerk)
            ->get(route('purchasing.orders.receive.create', $dropship))
            ->assertRedirectToRoute('purchasing.orders.show', $dropship);
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $dropship), [
                'posting_date' => now()->toDateString(),
                'idempotency_key' => (string) Str::uuid(),
                'post' => true,
                'lines' => [['purchase_order_line_id' => $dropshipLine->id, 'qty' => '5', 'uom_id' => $this->bottle->base_uom_id, 'to_location_id' => Location::query()->where('code', 'MAIN/RCV')->value('id')]],
            ])
            ->assertSessionHasErrors('document');
        $this->assertSame(0, StockDocument::query()->count());

        $normal = $this->sentOrder(dropship: false);
        $normalLine = $normal->lines()->firstOrFail();

        $this->actingAs($manager)
            ->get(route('purchasing.orders.show', $normal))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('receiving.can.receive', true)
                ->where('receiving.dropship', null)
                ->where('order.status_label', 'Sent'));
        $this->actingAs($this->clerk)
            ->get(route('purchasing.orders.dropship.create', $normal))
            ->assertRedirectToRoute('purchasing.orders.show', $normal);
        $this->confirm($normal, [['purchase_order_line_id' => $normalLine->id, 'qty' => '5']])->assertSessionHasErrors('document');
        $this->assertSame(0, StockDocument::query()->count());
    }

    public function test_the_confirm_page_lists_the_open_lines(): void
    {
        $order = $this->sentOrder();

        $this->actingAs($this->clerk)
            ->get(route('purchasing.orders.dropship.create', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/confirm-dropship')
                ->where('order.customer_name', 'Mercado Foods Inc.')
                ->where('lines.0.open', '100')
                ->where('lines.0.lot_tracked', false)
                ->where('lines.0.unit_cost', null)
                ->has('idempotencyKey'));
    }

    public function test_posting_needs_the_post_key_on_top_of_create(): void
    {
        $order = $this->sentOrder();
        $planner = User::factory()->withRole('production_planner')->create();

        $this->actingAs($planner)
            ->post(route('purchasing.orders.dropship.store', $order), $this->payload([['purchase_order_line_id' => $order->lines()->value('id'), 'qty' => '1']]))
            ->assertForbidden();
        $this->assertSame(0, DropshipConfirmation::query()->count());
    }

    public function test_reversal_is_refused_below_invoiced_or_returned_qty_and_once_billed(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']])->assertSessionHasNoErrors();
        $document = StockDocument::query()->where('doc_type', DocumentType::Dropship)->sole();

        $invoice = $this->postedInvoice($line, '40');
        $this->reverse($document)->assertSessionHasErrors('lines.0.qty');
        $this->assertNull($document->refresh()->reversed_by_id);

        app(SupplierInvoiceService::class)->void($invoice, $this->accountant, 'Keyed twice.');

        $confirmation = DropshipConfirmation::query()->sole();
        $confirmation->billed_at = now();
        $confirmation->billed_reference = 'SI-CUST-1';
        $confirmation->save();
        $this->reverse($document)->assertSessionHasErrors(['document' => "Drop-ship delivery {$document->number} is already marked billed to the customer (SI-CUST-1), so it cannot be reversed."]);

        $confirmation->billed_at = null;
        $confirmation->save();
        $this->reverse($document)->assertSessionHasNoErrors();

        $reversal = StockDocument::query()->findOrFail($document->refresh()->reversed_by_id);
        $this->assertSame('0.0000', $line->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);
        $entry = InventoryJournalEntry::query()->where('stock_document_id', $reversal->id)->sole();
        $this->assertSame(['2110', '2115', '340.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);

        // A reversed delivery is not listed for billing.
        $this->actingAs($this->accountant)
            ->get(route('purchasing.dropship.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('deliveries.data', []));
    }

    public function test_supplier_invoices_three_way_match_against_delivered_qty_and_clear_grni(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']])->assertSessionHasNoErrors();

        $over = app(SupplierInvoiceService::class)->create($this->buyer, $this->invoicePayload($line, '60'), true);
        $this->assertSame(SupplierInvoiceStatus::Exception, $over->status);
        app(SupplierInvoiceService::class)->cancel($over, $this->buyer, 'Wrong qty.');

        $invoice = $this->postedInvoice($line, '40');

        $this->assertSame(SupplierInvoiceStatus::Posted, $invoice->status);
        $this->assertSame('40.0000', $line->refresh()->qty_invoiced);
        $grni = PurchaseJournalEntry::query()
            ->where('source_type', $invoice->getMorphClass())
            ->where('source_id', $invoice->id)
            ->where('debit_account', '2110')
            ->sole();
        $this->assertSame('340.0000', $grni->amount);
    }

    public function test_the_not_yet_billed_list_masks_amounts_and_mark_billed_keeps_separation_of_duties(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $admin = User::factory()->admin()->create();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']], [], $admin)->assertSessionHasNoErrors();
        $confirmation = DropshipConfirmation::query()->sole();
        $number = StockDocument::query()->where('doc_type', DocumentType::Dropship)->value('number');

        $this->actingAs($this->accountant)
            ->get(route('purchasing.dropship.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/dropship/index')
                ->where('counts.open', 1)
                ->where('deliveries.data.0.order.number', $order->number)
                ->where('deliveries.data.0.customer', 'Mercado Foods Inc.')
                ->where('deliveries.data.0.customer_ref', 'MF-PO-88')
                ->where('deliveries.data.0.supplier_dr_no', 'DR-5521')
                ->where('deliveries.data.0.document.number', $number)
                ->where('deliveries.data.0.items.0.qty', '40')
                ->where('deliveries.data.0.clearing', '340.00')
                ->where('can.mark_billed', true));

        $manager = User::factory()->withRole('inventory_manager')->create();
        $this->actingAs($manager)
            ->get(route('purchasing.dropship.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deliveries.data.0.clearing', null)
                ->where('deliveries.data.0.amount', null)
                ->where('can.mark_billed', false));
        $this->actingAs($manager)->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => 'SI-1'])->assertForbidden();

        // The person who confirmed the delivery cannot mark it billed.
        $this->actingAs($admin)->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => 'SI-1'])->assertSessionHasErrors('document');
        $this->actingAs($this->accountant)->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => ' '])->assertSessionHasErrors('billed_reference');
        $this->assertNull($confirmation->refresh()->billed_at);

        $this->actingAs($this->accountant)
            ->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => 'CI-2026-0042'])
            ->assertSessionHasNoErrors();
        $confirmation->refresh();
        $this->assertNotNull($confirmation->billed_at);
        $this->assertSame($this->accountant->id, $confirmation->billed_by);
        $this->assertSame('CI-2026-0042', $confirmation->billed_reference);

        $this->actingAs($this->accountant)->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => 'again'])->assertSessionHasErrors('document');
        $this->actingAs($this->accountant)
            ->get(route('purchasing.dropship.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('deliveries.data', [])->where('counts.billed', 1));
        $this->actingAs($this->accountant)
            ->get(route('purchasing.dropship.index', ['status' => 'billed']))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('deliveries.data.0.billed.reference', 'CI-2026-0042'));
    }

    public function test_the_open_list_exports_to_csv(): void
    {
        $order = $this->sentOrder();
        $this->confirm($order, [['purchase_order_line_id' => $order->lines()->value('id'), 'qty' => '40']])->assertSessionHasNoErrors();
        $number = (string) StockDocument::query()->where('doc_type', DocumentType::Dropship)->value('number');

        $response = $this->actingAs($this->accountant)->get(route('purchasing.dropship.export'))->assertOk()->assertDownload();
        $csv = $response->streamedContent();
        $this->assertStringContainsString('Clearing (PHP)', $csv);
        $this->assertStringContainsString($number, $csv);
        $this->assertStringContainsString('340.00', $csv);

        $manager = User::factory()->withRole('inventory_manager')->create();
        $masked = $this->actingAs($manager)->get(route('purchasing.dropship.export'))->streamedContent();
        $this->assertStringNotContainsString('Clearing', $masked);
    }

    public function test_a_customer_return_ships_back_with_a_ds_return_document_and_settles(): void
    {
        $this->setFeature(PurchasingFeature::VendorReturns, true);
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']])->assertSessionHasNoErrors();
        $delivery = StockDocumentLine::query()->whereHas('document', fn ($query) => $query->where('doc_type', DocumentType::Dropship))->sole();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.returns.create', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('dropship', true)
                ->where('locations', [])
                ->where('lines.0.id', $delivery->id)
                ->where('lines.0.available', '40'));

        $this->actingAs($this->buyer)
            ->post(route('purchasing.returns.store', $order), [
                'settlement' => 'debit_memo',
                'reason' => 'Customer rejected cracked bottles.',
                'lines' => [['stock_document_line_id' => $delivery->id, 'qty' => '10']],
            ])
            ->assertSessionHasNoErrors();
        $return = VendorReturn::query()->sole();
        $this->assertSame(Location::system(LocationType::Customer)->id, $return->lines()->sole()->from_location_id);
        $return->status = VendorReturnStatus::Approved;
        $return->save();

        $manager = User::factory()->withRole('inventory_manager')->create();
        $this->actingAs($manager)->post(route('purchasing.returns.ship', $return))->assertSessionHasNoErrors();

        $return->refresh();
        $document = StockDocument::query()->findOrFail($return->stock_document_id);
        $this->assertSame(DocumentType::Dropship, $document->doc_type);
        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame(Location::system(LocationType::Customer)->id, $document->from_location_id);
        $this->assertSame(Location::system(LocationType::Supplier)->id, $document->to_location_id);
        $entry = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->sole();
        $this->assertSame(['2110', '2115', '85.0000'], [$entry->debit_account, $entry->credit_account, $entry->amount]);

        // The return does not count as a delivery; it is a credit return on the PO line. Nothing was invoiced, so
        // no debit memo is needed and the return settles on shipping.
        $line->refresh();
        $this->assertSame('40.0000', $line->qty_received);
        $this->assertSame('10.0000', $line->qty_returned);
        $this->assertSame('10.0000', $line->qty_returned_credit);
        $this->assertSame(VendorReturnStatus::Settled, $return->status);

        // The not-yet-billed list nets the return off the clearing amount.
        $this->actingAs($this->accountant)
            ->get(route('purchasing.dropship.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('deliveries.data.0.amount', '340.00')
                ->where('deliveries.data.0.returned', '85.00')
                ->where('deliveries.data.0.clearing', '255.00'));

        // The delivery cannot be reversed below what was returned.
        $this->reverse(StockDocument::query()->findOrFail($delivery->document_id))->assertSessionHasErrors('lines.0.qty');
    }

    public function test_a_replacement_return_reopens_the_qty_for_another_delivery(): void
    {
        $this->setFeature(PurchasingFeature::VendorReturns, true);
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '100']])->assertSessionHasNoErrors();
        $delivery = StockDocumentLine::query()->whereHas('document', fn ($query) => $query->where('doc_type', DocumentType::Dropship))->sole();
        $service = app(VendorReturnService::class);
        $return = $service->create($order, $this->buyer, [
            'settlement' => 'replacement',
            'reason' => 'Wrong colour.',
            'lines' => [['stock_document_line_id' => $delivery->id, 'qty' => '20']],
        ]);
        $return->status = VendorReturnStatus::Approved;
        $return->save();
        $service->ship($return, $this->clerk);

        $this->assertSame('80.0000', $line->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);
        $this->assertSame(VendorReturnStatus::Shipped, $return->refresh()->status);

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '20']])->assertSessionHasNoErrors();
        $this->assertSame('100.0000', $line->refresh()->qty_received);
        $this->assertSame(VendorReturnStatus::Settled, $return->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
    }

    public function test_drop_ship_orders_are_not_planning_supply(): void
    {
        $this->sentOrder();
        $normal = $this->sentOrder(dropship: false);

        $rows = app(PurchaseOrderSupplySource::class)->openSupply($this->bottle->id, now()->subMonth()->toImmutable(), now()->addMonth()->toImmutable());

        $this->assertSame([$normal->lines()->value('id')], array_column($rows, 'source_id'));
    }

    public function test_with_the_toggle_off_everything_is_hidden_and_refused(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['photo' => UploadedFile::fake()->image('dr.jpg')])->assertSessionHasNoErrors();
        $confirmation = DropshipConfirmation::query()->sole();
        $this->setFeature(PurchasingFeature::Dropship, false);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('receiving.dropship', null)->where('receiving.can.receive', false));

        $this->actingAs($this->clerk)->get(route('purchasing.orders.dropship.create', $order))->assertNotFound();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']])->assertNotFound();
        $this->actingAs($this->accountant)->get(route('purchasing.dropship.index'))->assertNotFound();
        $this->actingAs($this->accountant)->get(route('purchasing.dropship.export'))->assertNotFound();
        $this->actingAs($this->buyer)->get(route('purchasing.dropship.photo', $confirmation))->assertNotFound();
        $this->actingAs($this->accountant)->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => 'X'])->assertNotFound();

        $this->assertSame(1, DropshipConfirmation::query()->count());
        $this->assertNull($confirmation->refresh()->billed_at);
    }

    // ------------------------------------------------------------------ QA fixes

    public function test_an_order_with_a_confirmed_delivery_stays_drop_ship_even_after_the_reversal(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']])->assertSessionHasNoErrors();
        $this->reverse(StockDocument::query()->where('doc_type', DocumentType::Dropship)->sole())->assertSessionHasNoErrors();
        $this->assertSame('0.0000', $line->refresh()->qty_received);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), [
                'supplier_id' => $this->supplier->id,
                'order_date' => now()->toDateString(),
                'is_dropship' => false,
                'lines' => [['id' => $line->id, 'line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable']],
            ])
            ->assertSessionHasErrors(['is_dropship' => "Deliveries to the customer were already confirmed on {$order->number}, so it stays a drop-ship order."]);
        $this->assertNull($order->refresh()->pending_revision);
        $this->assertTrue($order->is_dropship);
    }

    public function test_reversing_a_delivery_locks_its_confirmation_like_mark_billed_does(): void
    {
        $order = $this->sentOrder();
        $this->confirm($order, [['purchase_order_line_id' => $order->lines()->value('id'), 'qty' => '10']])->assertSessionHasNoErrors();
        $document = StockDocument::query()->where('doc_type', DocumentType::Dropship)->sole();

        // SQLite drops FOR UPDATE; there a grammar that keeps it as a comment shows which reads lock.
        // Other engines (MySQL in CI) emit the real "for update".
        $connection = DB::connection();
        $sqlite = $connection->getDriverName() === 'sqlite';

        if ($sqlite) {
            $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
            {
                protected function compileLock(Builder $query, $value)
                {
                    return $value === true ? '/* for update */' : '';
                }
            });
        }

        $locked = [];
        DB::listen(function (QueryExecuted $query) use (&$locked): void {
            if (preg_match('/from [`"]dropship_confirmations[`"]/', $query->sql) === 1 && preg_match('/for update/i', $query->sql) === 1) {
                $locked[] = $query->sql;
            }
        });

        try {
            $this->reverse($document)->assertSessionHasNoErrors();
        } finally {
            if ($sqlite) {
                $connection->useDefaultQueryGrammar();
            }
        }

        $this->assertNotNull($document->refresh()->reversed_by_id);
        $this->assertNotEmpty($locked, 'The reversal reads the confirmation without a lock.');
    }

    public function test_the_key_is_a_uuid_and_the_posting_key_is_company_scoped(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();

        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['idempotency_key' => str_repeat('k', 100)])
            ->assertSessionHasErrors('idempotency_key');
        $this->assertSame(0, DropshipConfirmation::query()->count());

        $key = (string) Str::uuid();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['idempotency_key' => $key])->assertSessionHasNoErrors();
        $this->assertTrue(PostingRequest::query()->where('idempotency_key', "dropship-confirm:{$order->company_id}:{$key}")->exists());
        $this->assertLessThanOrEqual(100, strlen(DropshipService::postingKey(PHP_INT_MAX, $key)));
    }

    public function test_the_list_and_the_export_read_returns_once_per_page_and_export_keeps_the_delivery_date_order(): void
    {
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $returnQueries = function (callable $request): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $request();
            $count = count(array_filter(DB::getQueryLog(), fn (array $query): bool => preg_match('/from [`"]vendor_return_lines[`"]/', $query['query']) === 1));
            DB::disableQueryLog();

            return $count;
        };
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['supplier_dr_no' => 'DR-LATE'])->assertSessionHasNoErrors();
        $orderPage = $returnQueries(fn () => $this->actingAs($this->buyer)->get(route('purchasing.orders.show', $order))->assertOk());
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['supplier_dr_no' => 'DR-EARLY', 'delivered_on' => now()->subDay()->toDateString()])->assertSessionHasNoErrors();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '10']], ['supplier_dr_no' => 'DR-MID'])->assertSessionHasNoErrors();

        $this->assertSame(1, $returnQueries(fn () => $this->actingAs($this->accountant)->get(route('purchasing.dropship.index'))->assertOk()));
        $this->assertSame($orderPage, $returnQueries(fn () => $this->actingAs($this->buyer)->get(route('purchasing.orders.show', $order))->assertOk()));

        $csv = '';
        $queries = $returnQueries(function () use (&$csv): void {
            $csv = (string) $this->actingAs($this->accountant)->get(route('purchasing.dropship.export'))->streamedContent();
        });
        $this->assertSame(1, $queries);
        $early = strpos($csv, 'DR-EARLY');
        $late = strpos($csv, 'DR-LATE');
        $this->assertNotFalse($early);
        $this->assertNotFalse($late);
        $this->assertLessThan($late, $early);
    }

    public function test_a_fully_returned_delivery_is_not_open_and_cannot_be_marked_billed(): void
    {
        $this->setFeature(PurchasingFeature::VendorReturns, true);
        $order = $this->sentOrder();
        $line = $order->lines()->firstOrFail();
        $this->confirm($order, [['purchase_order_line_id' => $line->id, 'qty' => '40']])->assertSessionHasNoErrors();
        $delivery = StockDocumentLine::query()->whereHas('document', fn ($query) => $query->where('doc_type', DocumentType::Dropship))->sole();
        $service = app(VendorReturnService::class);
        $return = $service->create($order, $this->buyer, [
            'settlement' => 'debit_memo',
            'reason' => 'Customer refused the whole lot.',
            'lines' => [['stock_document_line_id' => $delivery->id, 'qty' => '40']],
        ]);
        $return->status = VendorReturnStatus::Approved;
        $return->save();
        $service->ship($return, $this->clerk);
        $confirmation = DropshipConfirmation::query()->sole();

        $this->actingAs($this->accountant)
            ->get(route('purchasing.dropship.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('deliveries.data', [])->where('counts.open', 0));
        $csv = (string) $this->actingAs($this->accountant)->get(route('purchasing.dropship.export'))->streamedContent();
        $this->assertStringNotContainsString((string) StockDocument::query()->whereKey($delivery->document_id)->value('number'), $csv);

        $this->actingAs($this->accountant)->post(route('purchasing.dropship.billed', $confirmation), ['billed_reference' => 'CI-1'])
            ->assertSessionHasErrors('document');
        $this->assertStringContainsString('there is nothing to bill', (string) session('errors')->first('document'));
        $this->assertNull($confirmation->refresh()->billed_at);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $extra
     */
    private function confirm(PurchaseOrder $order, array $lines, array $extra = [], ?User $user = null): TestResponse
    {
        $payload = [...$this->payload($lines), ...$extra];
        $files = array_filter($payload, fn ($value): bool => $value instanceof UploadedFile);

        $this->actingAs($user ?? $this->clerk);

        return $this->call('POST', route('purchasing.orders.dropship.store', $order), array_diff_key($payload, $files), [], $files);
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function payload(array $lines): array
    {
        return [
            'delivered_on' => now()->toDateString(),
            'received_by_name' => 'Ana Lim',
            'supplier_dr_no' => 'DR-5521',
            'idempotency_key' => (string) Str::uuid(),
            'lines' => $lines,
        ];
    }

    private function reverse(StockDocument $document): TestResponse
    {
        return $this->actingAs($this->clerk)
            ->post(route('inventory.documents.reverse', $document), ['idempotency_key' => (string) Str::uuid()]);
    }

    /** @return array<string, mixed> */
    private function invoicePayload(PurchaseOrderLine $line, string $qty): array
    {
        return [
            'supplier_invoice_no' => 'PPS-'.Str::random(6),
            'invoice_date' => now()->toDateString(),
            'lines' => [['purchase_order_line_id' => $line->id, 'qty' => $qty, 'unit_price' => '8.50']],
        ];
    }

    private function postedInvoice(PurchaseOrderLine $line, string $qty): SupplierInvoice
    {
        $service = app(SupplierInvoiceService::class);
        $invoice = $service->create($this->buyer, $this->invoicePayload($line, $qty), true);
        $this->assertSame(SupplierInvoiceStatus::Matched, $invoice->status);

        return $service->post($invoice, $this->accountant);
    }

    private function sentOrder(bool $dropship = true, ?Item $item = null, string $price = '8.50', string $currency = 'PHP', string $fxRate = '1', bool $pricesIncludeVat = false): PurchaseOrder
    {
        $item ??= $this->bottle;

        if ($currency !== 'PHP') {
            $this->setFeature(PurchasingFeature::MultiCurrency, true);
        }

        $settings = PurchasingSetting::current();
        $settings->prices_include_vat = $pricesIncludeVat;
        $settings->save();

        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'currency' => $currency,
            'fx_rate' => $fxRate,
            ...($dropship ? [
                'is_dropship' => true,
                'dropship_customer_name' => 'Mercado Foods Inc.',
                'dropship_address' => "12 Rizal Ave\nCebu City",
                'dropship_customer_ref' => 'MF-PO-88',
            ] : []),
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $item->id, 'qty' => '100', 'uom_id' => $item->base_uom_id, 'unit_price' => $price, 'vat_type' => 'vatable'],
            ],
        ]);
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();
        $this->assertSame($dropship, $order->is_dropship);

        return $order->refresh();
    }

    private function setFeature(PurchasingFeature $feature, bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), $feature->value => $on];
        $settings->save();
    }
}
