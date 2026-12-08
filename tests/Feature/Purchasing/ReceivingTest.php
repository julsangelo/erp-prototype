<?php

namespace Tests\Feature\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\PostingService;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Permission;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\PurchasingSetting;
use App\Models\ReceiptApproval;
use App\Models\Role;
use App\Models\ServiceAcceptance;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use App\Models\Supplier;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseOrderService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class ReceivingTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private User $clerk;

    private Supplier $supplier;

    private Item $bottle;

    private Item $label;

    private Location $receiving;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->supplier = Supplier::factory()->create(['name' => 'Pacific Pack & Supply Inc.']);
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml', 'is_purchasable' => true]);
        $this->label = Item::factory()->create(['sku' => 'PK-0012', 'name' => 'Label', 'is_purchasable' => true]);
        $this->receiving = Location::query()->where('code', 'MAIN/RCV')->firstOrFail();
    }

    public function test_partial_then_full_receipts_move_the_order_status_and_carry_the_po_price(): void
    {
        $order = $this->sentOrder();
        [$bottle, $label, $film] = $order->lines;

        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $bottle->id, 'qty' => '60'],
                ['purchase_order_line_id' => $label->id, 'qty' => ''],
            ], post: true))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchasing.orders.show', $order));

        $document = StockDocument::query()->sole();
        $this->assertSame(DocumentType::Receipt, $document->doc_type);
        $this->assertSame(DocumentStatus::Posted, $document->status);
        $this->assertSame($order->number, $document->reference);
        $this->assertSame('Pacific Pack & Supply Inc.', $document->partner_name);
        $this->assertSame($order->getMorphClass(), $document->source_type);
        $this->assertSame($order->id, $document->source_id);

        $line = StockDocumentLine::query()->sole();
        $this->assertSame($bottle->id, (int) $line->getAttribute('purchase_order_line_id'));
        $this->assertSame('8.500000', $line->unit_cost);
        $this->assertSame('60.0000', $bottle->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);
        $this->assertTrue(ActivityLog::query()->where('event', 'purchase_order.received')->where('subject_id', $order->id)->exists());

        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $bottle->id, 'qty' => '40'],
                ['purchase_order_line_id' => $label->id, 'qty' => '200'],
            ], post: true))
            ->assertSessionHasNoErrors();

        $this->assertSame('100.0000', $bottle->refresh()->qty_received);
        $this->assertSame('200.0000', $label->refresh()->qty_received);
        // The non-stock line is still open.
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        $this->confirmDelivery($order, $film, '10')->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
    }

    public function test_saving_without_posting_leaves_a_linked_draft_and_posting_it_later_updates_the_order(): void
    {
        $order = $this->sentOrder();
        $bottle = $order->lines[0];

        $response = $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $bottle->id, 'qty' => '30'],
            ]))
            ->assertSessionHasNoErrors();

        $document = StockDocument::query()->sole();
        $response->assertRedirect(route('inventory.documents.show', $document));
        $this->assertSame(DocumentStatus::Draft, $document->status);
        $this->assertSame('0.0000', $bottle->refresh()->qty_received);

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $this->assertSame('30.0000', $bottle->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);
    }

    public function test_receipt_cost_is_net_of_vat_times_fx_in_the_receipt_unit(): void
    {
        $settings = PurchasingSetting::current();
        $settings->prices_include_vat = true;
        $settings->save();

        $case = Uom::query()->create([
            'company_id' => Company::current()->id,
            'category_id' => Uom::query()->whereKey($this->bottle->base_uom_id)->value('category_id'),
            'name' => 'Case of 24',
            'symbol' => 'case',
            'ratio' => '24',
            'rounding_precision' => 2,
        ]);
        $order = $this->sentOrder([
            ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '10', 'uom_id' => $case->id, 'unit_price' => '240', 'vat_type' => 'vatable'],
        ]);
        $order->fx_rate = '2';
        $order->save();
        $line = $order->lines[0];

        // The order was priced VAT-inclusive; switching the setting off later must not change receipt cost.
        $settings->prices_include_vat = false;
        $settings->save();

        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $line->id, 'qty' => '48', 'uom_id' => $this->bottle->base_uom_id],
            ], post: true))
            ->assertSessionHasNoErrors();

        // 2,400 / 1.12 = 2,142.8571 net for 10 cases → 214.28571 per case × fx 2 ÷ 24 pcs = 17.857143 per pc.
        $this->assertSame('17.857143', StockDocumentLine::query()->sole()->unit_cost);
        $this->assertSame('2.0000', $line->refresh()->qty_received);
    }

    public function test_switching_prices_to_vat_inclusive_after_approval_keeps_the_exclusive_po_price(): void
    {
        $order = $this->sentOrder([
            ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable'],
            ['line_type' => 'non_stock', 'description' => 'Shrink film roll', 'expense_account' => '6150 Factory supplies', 'qty' => '10', 'uom_label' => 'rolls', 'unit_price' => '1120', 'vat_type' => 'vatable'],
        ]);
        $settings = PurchasingSetting::current();
        $settings->prices_include_vat = true;
        $settings->save();

        $this->postReceipt($order, [['purchase_order_line_id' => $order->lines[0]->id, 'qty' => '10']]);
        $this->confirmDelivery($order, $order->lines[1], '1')->assertSessionHasNoErrors();

        $this->assertSame('8.500000', StockDocumentLine::query()->sole()->unit_cost);
        $this->assertSame('1120.0000', PurchaseJournalEntry::query()->sole()->amount);
    }

    public function test_reversing_a_receipt_reduces_received_qty_and_status(): void
    {
        $order = $this->sentOrder();
        $bottle = $order->lines[0];
        $document = $this->postReceipt($order, [['purchase_order_line_id' => $bottle->id, 'qty' => '60']]);

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.reverse', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasNoErrors();

        $reversal = StockDocument::query()->findOrFail($document->refresh()->reversed_by_id);
        $this->assertSame($bottle->id, (int) StockDocumentLine::query()->where('document_id', $reversal->id)->sole()->getAttribute('purchase_order_line_id'));
        $this->assertSame('0.0000', $bottle->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Sent, $order->refresh()->status);
        $this->assertTrue(ActivityLog::query()->where('event', 'purchase_order.receipt_reversed')->exists());
    }

    public function test_reversal_is_refused_when_the_qty_is_already_invoiced(): void
    {
        $order = $this->sentOrder();
        $bottle = $order->lines[0];
        $document = $this->postReceipt($order, [['purchase_order_line_id' => $bottle->id, 'qty' => '60']]);
        PurchaseOrderLine::query()->whereKey($bottle->id)->update(['qty_invoiced' => '50']);

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.reverse', $document), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('lines.0.qty');

        $this->assertNull($document->refresh()->reversed_by_id);
        $this->assertSame('60.0000', $bottle->refresh()->qty_received);
    }

    public function test_over_receipt_beyond_the_tolerance_waits_for_approval_and_nothing_moves(): void
    {
        $settings = InventorySetting::current();
        $settings->over_receipt_tolerance_pct = '5';
        $settings->save();
        $order = $this->sentOrder();
        $bottle = $order->lines[0];

        // 105 of 100 is within the tolerance; 106 is not: the draft is saved, not posted, and an approval is raised.
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $order->lines[1]->id, 'qty' => ''],
                ['purchase_order_line_id' => $bottle->id, 'qty' => '106'],
            ], post: true))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('purchasing.orders.show', $order));

        $draft = StockDocument::query()->sole();
        $this->assertSame(DocumentStatus::Draft, $draft->status);
        $this->assertSame(1, ReceiptApproval::query()->where('stock_document_id', $draft->id)->count());
        $this->assertSame(0, StockMove::query()->count());
        $this->assertSame('0.0000', $bottle->refresh()->qty_received);

        // Posting the draft from Inventory is still refused until the approval is given.
        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $draft), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('lines.0.qty');

        $this->assertSame(DocumentStatus::Draft, $draft->refresh()->status);
        $this->assertSame(0, StockMove::query()->count());

        $this->postReceipt($order, [['purchase_order_line_id' => $bottle->id, 'qty' => '105']]);
        $this->assertSame('105.0000', $bottle->refresh()->qty_received);
    }

    public function test_receipts_against_closed_or_cancelled_orders_are_refused(): void
    {
        $order = $this->sentOrder();
        $bottle = $order->lines[0];
        $draft = $this->createReceipt($order, [['purchase_order_line_id' => $bottle->id, 'qty' => '10']]);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.close', $order), ['reason' => 'Supplier stopped the line.'])
            ->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Closed, $order->refresh()->status);

        try {
            app(PostingService::class)->post($draft, $this->clerk, (string) Str::uuid());
            $this->fail('Posting against a closed order should be refused.');
        } catch (DocumentStateException $exception) {
            $this->assertStringContainsString('Closed', $exception->getMessage());
        }

        $this->assertSame(0, StockMove::query()->count());
        $this->assertSame(DocumentStatus::Draft, $draft->refresh()->status);

        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $bottle->id, 'qty' => '10'],
            ], post: true))
            ->assertSessionHasErrors('document');

        $this->actingAs($this->clerk)->get(route('purchasing.orders.receive.create', $order))
            ->assertRedirect(route('purchasing.orders.show', $order));

        $cancelled = $this->sentOrder();
        $cancelledDraft = $this->createReceipt($cancelled, [['purchase_order_line_id' => $cancelled->lines[0]->id, 'qty' => '10']]);
        app(PurchaseOrderService::class)->cancel($cancelled, $this->buyer, 'Duplicate order.');

        $this->actingAs($this->clerk)
            ->post(route('inventory.documents.post', $cancelledDraft), ['idempotency_key' => (string) Str::uuid()])
            ->assertSessionHasErrors('document');
        $this->assertSame(0, StockMove::query()->count());
    }

    public function test_draft_orders_cannot_be_received(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->orderPayload());

        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $order->lines[0]->id, 'qty' => '10'],
            ]))
            ->assertSessionHasErrors('document');

        $this->assertSame(0, StockDocument::query()->count());
    }

    public function test_confirming_a_non_stock_delivery_journals_the_expense_against_grni(): void
    {
        $order = $this->sentOrder();
        $film = $order->lines[2];

        $this->confirmDelivery($order, $film, '4', 'Partial roll delivery')->assertSessionHasNoErrors();

        $receipt = PurchaseReceipt::query()->sole();
        $this->assertSame('4.0000', $receipt->qty);
        $this->assertSame($this->clerk->id, $receipt->received_by);
        $this->assertSame('4.0000', $film->refresh()->qty_received);
        $this->assertSame(0, StockMove::query()->count());

        $entry = PurchaseJournalEntry::query()->sole();
        $this->assertSame('6150', $entry->debit_account);
        $this->assertSame('2110', $entry->credit_account);
        $this->assertSame('5000.0000', $entry->amount);
        $this->assertSame($receipt->getMorphClass(), $entry->source_type);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        // Over the tolerance (5%) is refused.
        $this->confirmDelivery($order, $film, '7')->assertSessionHasErrors('qty');
        $this->assertSame('4.0000', $film->refresh()->qty_received);
    }

    public function test_confirming_an_asset_delivery_posts_to_asset_clearing(): void
    {
        $order = $this->sentOrder([
            ['line_type' => 'asset', 'description' => 'Handheld label applicator', 'asset_class' => 'Equipment', 'qty' => '1', 'uom_label' => 'unit', 'unit_price' => '45000', 'vat_type' => 'vatable'],
        ]);
        $order->fx_rate = '1.5';
        $order->save();

        $this->confirmDelivery($order, $order->lines[0], '1')->assertSessionHasNoErrors();

        $entry = PurchaseJournalEntry::query()->sole();
        $this->assertSame('1590', $entry->debit_account);
        $this->assertSame('2110', $entry->credit_account);
        $this->assertSame('67500.0000', $entry->amount);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);
    }

    public function test_confirm_delivery_refuses_stock_and_service_lines(): void
    {
        $order = $this->sentOrder();

        $this->confirmDelivery($order, $order->lines[0], '1')->assertSessionHasErrors('purchase_order_line_id');
        $this->assertSame(0, PurchaseReceipt::query()->count());
    }

    public function test_service_acceptance_is_cumulative_capped_at_100_and_journals_each_increment(): void
    {
        $order = $this->sentOrder([
            ['line_type' => 'service', 'description' => 'Label artwork revision', 'expense_account' => '6420 Design services', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '8000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC160'],
        ]);
        $service = $order->lines[0];

        $this->accept($order, $service, '40')->assertSessionHasNoErrors();
        $this->assertSame('0.4000', $service->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::PartiallyReceived, $order->refresh()->status);

        $this->accept($order, $service, '30')->assertSessionHasErrors(['pct' => 'Enter more than the 40% already accepted.']);
        $this->accept($order, $service, '110')->assertSessionHasErrors('pct');

        $this->accept($order, $service, '100')->assertSessionHasNoErrors();
        $this->assertSame('1.0000', $service->refresh()->qty_received);
        $this->assertSame(PurchaseOrderStatus::Received, $order->refresh()->status);

        $acceptances = ServiceAcceptance::query()->orderBy('id')->get();
        $this->assertSame(['40.0000', '60.0000'], $acceptances->pluck('pct_accepted')->all());
        $this->assertSame(['40.0000', '100.0000'], $acceptances->pluck('cumulative_pct')->all());

        $entries = PurchaseJournalEntry::query()->orderBy('id')->get();
        $this->assertSame(['3200.0000', '4800.0000'], $entries->pluck('amount')->all());
        $this->assertSame(['6420', '6420'], $entries->pluck('debit_account')->all());
        $this->assertSame(['2110', '2110'], $entries->pluck('credit_account')->all());

        // Received orders cannot be cancelled.
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.cancel', $order), ['reason' => 'No longer needed.'])
            ->assertSessionHasErrors('document');
    }

    public function test_closing_needs_a_reason_and_a_sent_or_later_order(): void
    {
        $order = $this->sentOrder();
        $this->postReceipt($order, [['purchase_order_line_id' => $order->lines[0]->id, 'qty' => '50']]);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $order), ['reason' => ''])->assertSessionHasErrors('reason');

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.close', $order), ['reason' => 'Rest is back-ordered for months.'])
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::Closed, $order->status);
        $this->assertSame('Rest is back-ordered for months.', $order->close_reason);
        $this->assertSame($this->buyer->id, $order->closed_by);
        $this->assertNotNull($order->closed_at);
        $this->assertTrue(ActivityLog::query()->where('event', 'purchase_order.closed')->exists());

        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $order), ['reason' => 'Again'])->assertSessionHasErrors('document');

        $draft = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->orderPayload());
        $this->actingAs($this->buyer)->post(route('purchasing.orders.close', $draft), ['reason' => 'Nope'])->assertSessionHasErrors('document');
    }

    public function test_the_receive_page_lists_open_stock_lines_and_the_order_page_shows_the_chain(): void
    {
        $order = $this->sentOrder();
        $this->postReceipt($order, [['purchase_order_line_id' => $order->lines[1]->id, 'qty' => '200']]);

        $this->actingAs($this->clerk)
            ->get(route('purchasing.orders.receive.create', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/receive')
                ->where('order.number', $order->number)
                ->has('lines', 1)
                ->where('lines.0.id', $order->lines[0]->id)
                ->where('lines.0.open', '100')
                ->where('lines.0.unit_cost', null)
                ->where('defaults.location_id', $this->receiving->id)
                ->where('can.post', true));

        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/show')
                ->has('receiving.receipts', 1)
                ->where('receiving.receipts.0.status', 'posted')
                ->where('receiving.can.receive', true)
                ->where('receiving.can.confirm_delivery', true)
                ->where('receiving.can.accept_service', false)
                ->where('receiving.can.close', true)
                ->has('receiving.delivery_lines', 1)
                ->where('order.lines.1.receipt', 'Received'));
    }

    public function test_the_receive_buttons_follow_the_stock_lines_toggle(): void
    {
        $order = $this->sentOrder();
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::StockLines->value => false];
        $settings->save();

        $this->actingAs($this->clerk)->get(route('purchasing.orders.receive.create', $order))->assertRedirect(route('purchasing.orders.show', $order));
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $order->lines[0]->id, 'qty' => '10'],
            ]))
            ->assertSessionHasErrors('document');
    }

    public function test_posting_needs_the_post_key_on_top_of_create(): void
    {
        $order = $this->sentOrder();
        $creator = User::factory()->create(['role_id' => Role::query()->create(['key' => 'gr_drafter', 'name' => 'GR drafter', 'is_system' => false])->id]);
        $creator->role?->permissions()->attach(Permission::query()->where('key', 'inventory.documents.create')->pluck('id')->all());

        $this->actingAs($creator)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload([
                ['purchase_order_line_id' => $order->lines[0]->id, 'qty' => '10'],
            ], post: true))
            ->assertForbidden();

        $this->assertSame(0, StockDocument::query()->count());
    }

    /**
     * @param  list<array<string, mixed>>|null  $lines
     * @return array<string, mixed>
     */
    private function orderPayload(?array $lines = null): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addWeek()->toDateString(),
            'lines' => $lines ?? [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'stock', 'item_id' => $this->label->id, 'qty' => '200', 'uom_id' => $this->label->base_uom_id, 'unit_price' => '0.45', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'non_stock', 'description' => 'Shrink film roll', 'expense_account' => '6150 Factory supplies', 'qty' => '10', 'uom_label' => 'rolls', 'unit_price' => '1250', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
            ],
        ];
    }

    /**
     * A purchase order moved straight to sent (the approval flow is covered in PurchaseOrderTest).
     *
     * @param  list<array<string, mixed>>|null  $lines
     */
    private function sentOrder(?array $lines = null): PurchaseOrder
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->orderPayload($lines));
        $order->status = PurchaseOrderStatus::Sent;
        $order->save();

        return $order->refresh();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function receivePayload(array $lines, bool $post = false): array
    {
        $defaults = ['uom_id' => $this->bottle->base_uom_id, 'to_location_id' => $this->receiving->id];

        return [
            'posting_date' => now()->toDateString(),
            'post' => $post,
            'idempotency_key' => (string) Str::uuid(),
            'lines' => array_map(fn (array $line): array => [...$defaults, ...$line], $lines),
        ];
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function createReceipt(PurchaseOrder $order, array $lines): StockDocument
    {
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload($lines))
            ->assertSessionHasNoErrors();

        return StockDocument::query()->latest('id')->firstOrFail();
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function postReceipt(PurchaseOrder $order, array $lines): StockDocument
    {
        $this->actingAs($this->clerk)
            ->post(route('purchasing.orders.receive.store', $order), $this->receivePayload($lines, post: true))
            ->assertSessionHasNoErrors();

        return StockDocument::query()->latest('id')->firstOrFail();
    }

    private function confirmDelivery(PurchaseOrder $order, PurchaseOrderLine $line, string $qty, ?string $note = null): TestResponse
    {
        return $this->actingAs($this->clerk)->post(route('purchasing.orders.deliveries.store', $order), [
            'purchase_order_line_id' => $line->id,
            'qty' => $qty,
            'received_at' => now()->toDateString(),
            'note' => $note,
        ]);
    }

    private function accept(PurchaseOrder $order, PurchaseOrderLine $line, string $pct): TestResponse
    {
        return $this->actingAs($this->clerk)->post(route('purchasing.orders.acceptances.store', $order), [
            'purchase_order_line_id' => $line->id,
            'pct' => $pct,
            'accepted_at' => now()->toDateString(),
        ]);
    }
}
