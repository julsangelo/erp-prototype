<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\InventoryBootstrapper;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Item;
use App\Models\Permission;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchasingSetting;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RfqQuoteStatus;
use App\Purchasing\Enums\RfqStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseRequestService;
use App\Purchasing\RfqService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class RfqTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private Supplier $sweet;

    private Supplier $visayas;

    private Supplier $luzon;

    private Item $sugar;

    private Item $salt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->sweet = Supplier::factory()->create(['name' => 'Sweet Co', 'payment_terms_days' => 30]);
        $this->visayas = Supplier::factory()->create(['name' => 'Visayas Sugar Corp']);
        $this->luzon = Supplier::factory()->create(['name' => 'Luzon Mills']);
        $this->sugar = Item::factory()->create(['sku' => 'RM-0003', 'name' => 'Cane sugar', 'is_purchasable' => true]);
        $this->salt = Item::factory()->create(['sku' => 'RM-0004', 'name' => 'Salt', 'is_purchasable' => true]);
    }

    public function test_the_lifecycle_from_draft_to_award_creates_a_draft_order_with_the_quoted_prices(): void
    {
        $this->actingAs($this->buyer)->post(route('purchasing.rfqs.store'), $this->payload())->assertSessionHasNoErrors();
        $rfq = Rfq::query()->sole();
        $this->assertMatchesRegularExpression('/^RFQ-\d{4}-0001$/', $rfq->number);
        $this->assertSame(RfqStatus::Draft, $rfq->status);
        $this->assertSame(3, $rfq->quotes()->count());
        $this->assertSame(2, $rfq->lines()->count());

        $this->put(route('purchasing.rfqs.update', $rfq), [...$this->payload(), 'notes' => 'Urgent'])->assertSessionHasNoErrors();
        $this->assertSame('Urgent', $rfq->refresh()->notes);

        $this->post(route('purchasing.rfqs.reply', [$rfq, $rfq->quotes()->first()]), $this->reply($rfq, '54', '5'))->assertSessionHasErrors('document');
        $this->post(route('purchasing.rfqs.send', $rfq))->assertSessionHasNoErrors();
        $this->assertSame(RfqStatus::Sent, $rfq->refresh()->status);
        $this->put(route('purchasing.rfqs.update', $rfq), $this->payload())->assertSessionHasErrors('document');

        [$sweet, $visayas, $luzon] = $this->quotes($rfq);
        $this->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), [...$this->reply($rfq, '54', '5'), 'lead_time_days' => 3, 'payment_terms_days' => 30, 'valid_until' => '2026-12-20'])->assertSessionHasNoErrors();
        $this->post(route('purchasing.rfqs.reply', [$rfq, $visayas]), $this->reply($rfq, '52.8', '5'))->assertSessionHasNoErrors();
        $this->post(route('purchasing.rfqs.decline', [$rfq, $luzon]))->assertSessionHasNoErrors();
        $this->assertSame(RfqQuoteStatus::Declined, $luzon->refresh()->status);

        $this->post(route('purchasing.rfqs.close', $rfq))->assertSessionHasNoErrors();
        $this->assertSame(RfqStatus::Closed, $rfq->refresh()->status);
        $this->post(route('purchasing.rfqs.reply', [$rfq, $visayas]), $this->reply($rfq, '50', '5'))->assertSessionHasErrors('document');

        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $luzon->id])->assertSessionHasErrors('quote_id');
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $sweet->id])->assertSessionHasNoErrors();

        $order = PurchaseOrder::query()->sole();
        $this->assertSame(PurchaseOrderStatus::Draft, $order->status);
        $this->assertSame($sweet->id, $order->rfq_quote_id);
        $this->assertSame($this->sweet->id, $order->supplier_id);
        $this->assertSame(30, $order->payment_terms_days);
        $this->assertSame(['54.000000', '5.000000'], $order->lines()->pluck('unit_price')->all());
        $this->assertSame(['6000.0000', '500.0000'], $order->lines()->pluck('qty_ordered')->all());

        $rfq->refresh();
        $this->assertSame(RfqStatus::Awarded, $rfq->status);
        $this->assertSame($sweet->id, $rfq->awarded_quote_id);
        $this->assertNotNull($rfq->awarded_at);
        $this->assertSame(RfqQuoteStatus::Awarded, $sweet->refresh()->status);
        $this->assertSame(RfqQuoteStatus::Lost, $visayas->refresh()->status);
        $this->assertSame(RfqQuoteStatus::Declined, $luzon->refresh()->status);

        $this->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('order.rfq.number', $rfq->number));
        $this->get(route('purchasing.rfqs.show', $rfq))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rfq.order.number', $order->number)->where('rfq.status', 'awarded'));
        $this->post(route('purchasing.rfqs.cancel', $rfq), ['reason' => 'Too late'])->assertSessionHasErrors('document');

        // The order goes through normal approval.
        app(PurchaseOrderService::class)->submit($order, $this->buyer);
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->refresh()->status);
    }

    public function test_awarding_a_request_raised_from_a_purchase_request_links_and_converts_its_lines(): void
    {
        $request = $this->approvedRequest();
        $lines = $request->lines->all();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.rfqs.create', ['request' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/rfqs/form')
                ->where('prefill.request.number', $request->number)
                ->has('prefill.lines', 2)
                ->where('prefill.lines.0.request_line_id', $lines[0]->id));

        $payload = [
            'request_id' => $request->id,
            'supplier_ids' => [$this->sweet->id],
            'lines' => [
                ['request_line_id' => $lines[0]->id, 'item_id' => $this->sugar->id, 'qty' => '6000', 'uom_id' => $this->sugar->base_uom_id],
                ['request_line_id' => $lines[1]->id, 'item_id' => $this->salt->id, 'qty' => '500', 'uom_id' => $this->salt->base_uom_id],
            ],
        ];
        $this->post(route('purchasing.rfqs.store'), $payload)->assertSessionHasNoErrors();
        $rfq = Rfq::query()->sole();
        $this->assertSame($request->id, $rfq->request_id);

        $this->post(route('purchasing.rfqs.send', $rfq));
        $quote = $rfq->quotes()->sole();
        $this->post(route('purchasing.rfqs.reply', [$rfq, $quote]), $this->reply($rfq, '54', '5'))->assertSessionHasNoErrors();
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $quote->id])->assertSessionHasNoErrors();

        $order = PurchaseOrder::query()->sole();
        $this->assertEqualsCanonicalizing([$lines[0]->id, $lines[1]->id], $order->lines()->pluck('request_line_id')->all());
        $this->assertSame(PurchaseRequestStatus::Converted, $request->refresh()->status);

        $this->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('order.requests.0.number', $request->number));
    }

    public function test_the_comparison_converts_prices_to_pesos_and_marks_the_lowest(): void
    {
        $this->setFeature(PurchasingFeature::MultiCurrency, true);
        $rfq = $this->sentRfq();
        [$sweet, $visayas, $luzon] = $this->quotes($rfq);

        $this->actingAs($this->buyer);
        $this->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), [...$this->reply($rfq, '54', '5'), 'lead_time_days' => 3])->assertSessionHasNoErrors();
        // USD 1.00 at 56 is PHP 56.00 per kg; the 52.80 PHP quote is the cheapest sugar, USD 0.10 the cheapest salt.
        $this->post(route('purchasing.rfqs.reply', [$rfq, $visayas]), [
            'currency' => 'USD',
            'fx_rate' => '56',
            'lead_time_days' => 7,
            'lines' => [
                ['rfq_line_id' => $rfq->lines()->pluck('id')[0], 'unit_price' => '1', 'min_qty' => '10000'],
                ['rfq_line_id' => $rfq->lines()->pluck('id')[1], 'unit_price' => '0.1'],
            ],
        ])->assertSessionHasNoErrors();
        $this->post(route('purchasing.rfqs.reply', [$rfq, $luzon]), [...$this->reply($rfq, '52.8', '5'), 'lead_time_days' => 2])->assertSessionHasNoErrors();

        $this->get(route('purchasing.rfqs.compare', $rfq))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/rfqs/compare')
                ->has('quotes', 3)
                ->where('lines.0.cells.0.php_unit_price', '54.00')
                ->where('lines.0.cells.1.unit_price', '1.00 USD')
                ->where('lines.0.cells.1.php_unit_price', '56.00')
                ->where('lines.0.cells.1.total', '336,000.00')
                ->where('lines.0.cells.1.above_need', true)
                ->where('lines.0.cells.0.best', false)
                ->where('lines.0.cells.1.best', false)
                ->where('lines.0.cells.2.best', true)
                ->where('lines.1.cells.0.php_unit_price', '5.00')
                ->where('lines.1.cells.1.php_unit_price', '5.60')
                ->where('lines.1.cells.0.best', true)
                ->where('quotes.0.total', '326,500.00')
                ->where('quotes.2.best_lead_time', true)
                ->where('quotes.0.best_lead_time', false)
                ->where('quotes.0.can_award', true));

        $this->get(route('purchasing.rfqs.export', $rfq))->assertOk()->assertDownload();

        // A minimum above the requested qty blocks the award until the supplier lowers it.
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $visayas->id])->assertSessionHasErrors('quote_id');
        $this->assertSame(0, PurchaseOrder::query()->count());
        $visayas->lines()->where('rfq_line_id', $rfq->lines()->pluck('id')[0])->update(['min_qty' => '6000']);

        // Awarding the USD quote hands currency and rate to the draft order.
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $visayas->id])->assertSessionHasNoErrors();
        $order = PurchaseOrder::query()->sole();
        $this->assertSame('USD', $order->currency);
        $this->assertSame('56.000000', $order->fx_rate);
        $this->assertSame('1.000000', $order->lines()->orderBy('id')->value('unit_price'));
    }

    public function test_a_reply_that_misses_a_line_cannot_be_awarded_and_a_reply_needs_a_price(): void
    {
        $rfq = $this->sentRfq();
        [$sweet] = $this->quotes($rfq);
        $this->actingAs($this->buyer);

        $this->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), ['lines' => [['rfq_line_id' => $rfq->lines()->value('id')]]])->assertSessionHasErrors('lines');
        $this->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), ['lines' => [['rfq_line_id' => $rfq->lines()->value('id'), 'unit_price' => '54']]])->assertSessionHasNoErrors();
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $sweet->id])->assertSessionHasErrors('quote_id');
        $this->assertSame(0, PurchaseOrder::query()->count());
        $this->assertSame(RfqStatus::Sent, $rfq->refresh()->status);
    }

    public function test_cancelling_needs_a_reason_and_works_until_the_request_is_awarded(): void
    {
        $this->actingAs($this->buyer);

        foreach (['draft', 'sent', 'closed'] as $state) {
            $rfq = $this->sentRfq();

            if ($state === 'draft') {
                $rfq = app(RfqService::class)->create($this->buyer, $this->payload());
            }

            if ($state === 'closed') {
                $this->post(route('purchasing.rfqs.close', $rfq));
            }

            $this->post(route('purchasing.rfqs.cancel', $rfq), ['reason' => ''])->assertSessionHasErrors('reason');
            $this->post(route('purchasing.rfqs.cancel', $rfq), ['reason' => 'Not needed.'])->assertSessionHasNoErrors();
            $rfq->refresh();
            $this->assertSame(RfqStatus::Cancelled, $rfq->status);
            $this->assertSame('Not needed.', $rfq->cancel_reason);
            $this->post(route('purchasing.rfqs.cancel', $rfq), ['reason' => 'Again'])->assertSessionHasErrors('document');
        }
    }

    public function test_a_request_needs_lines_stockable_items_and_active_suppliers(): void
    {
        $this->actingAs($this->buyer);
        $this->post(route('purchasing.rfqs.store'), [...$this->payload(), 'supplier_ids' => []])->assertSessionHasErrors('supplier_ids');
        $this->post(route('purchasing.rfqs.store'), [...$this->payload(), 'lines' => []])->assertSessionHasErrors('lines');
        $this->post(route('purchasing.rfqs.store'), [...$this->payload(), 'supplier_ids' => [$this->sweet->id, $this->sweet->id]])->assertSessionHasErrors('supplier_ids.1');
        $this->assertSame(0, Rfq::query()->count());
    }

    public function test_the_feature_toggle_hides_and_refuses_the_screens(): void
    {
        $rfq = $this->sentRfq();
        $this->setFeature(PurchasingFeature::Rfq, false);

        $this->actingAs($this->buyer)->get(route('purchasing.rfqs.index'))->assertNotFound();
        $this->get(route('purchasing.rfqs.create'))->assertNotFound();
        $this->get(route('purchasing.rfqs.show', $rfq))->assertNotFound();
        $this->get(route('purchasing.rfqs.compare', $rfq))->assertNotFound();
        $this->post(route('purchasing.rfqs.close', $rfq))->assertNotFound();
        $this->post(route('purchasing.rfqs.store'), $this->payload())->assertNotFound();
        $this->get(route('purchasing.orders.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('purchasing.features.rfq', false));
        $this->assertSame(RfqStatus::Sent, $rfq->refresh()->status);
    }

    public function test_prices_are_hidden_without_the_prices_permission_and_writes_need_the_manage_key(): void
    {
        $rfq = $this->sentRfq();
        [$sweet] = $this->quotes($rfq);
        $this->actingAs($this->buyer)->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), $this->reply($rfq, '54', '5'));
        $viewer = User::factory()->withRole('viewer')->create();

        $this->actingAs($viewer)
            ->get(route('purchasing.rfqs.compare', $rfq))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.view_prices', false)
                ->where('lines.0.cells.0.php_unit_price', null)
                ->where('lines.0.cells.0.best', false)
                ->where('quotes.0.total', null));
        $this->get(route('purchasing.rfqs.show', $rfq))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('rfq.quotes.0.lines.0.unit_price', null));
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $sweet->id])->assertForbidden();
        $this->get(route('purchasing.rfqs.create'))->assertForbidden();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.rfqs.compare', $rfq))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('lines.0.cells.0.php_unit_price', '54.00'));
    }

    public function test_an_expired_reply_or_one_with_a_minimum_above_the_requested_qty_cannot_be_awarded(): void
    {
        $rfq = $this->sentRfq();
        [$sweet, $visayas] = $this->quotes($rfq);
        $ids = $rfq->lines()->orderBy('id')->pluck('id')->all();
        $this->actingAs($this->buyer);

        $this->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), [...$this->reply($rfq, '54', '5'), 'valid_until' => now()->addDay()->toDateString()])->assertSessionHasNoErrors();
        RfqQuote::query()->whereKey($sweet->id)->update(['valid_until' => now()->subDay()->toDateString()]);
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $sweet->id])->assertSessionHasErrors(['quote_id' => 'This reply expired on '.now()->subDay()->format('d M Y').'. Ask the supplier to requote or choose another reply.']);

        $this->post(route('purchasing.rfqs.reply', [$rfq, $visayas]), ['lines' => [
            ['rfq_line_id' => $ids[0], 'unit_price' => '52', 'min_qty' => '6500'],
            ['rfq_line_id' => $ids[1], 'unit_price' => '5'],
        ]])->assertSessionHasNoErrors();
        $this->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $visayas->id])->assertSessionHasErrors('quote_id');
        $this->assertSame(0, PurchaseOrder::query()->count());
        $this->assertSame(RfqStatus::Sent, $rfq->refresh()->status);
    }

    public function test_awarding_needs_the_order_create_key_as_well_as_the_rfq_manage_key(): void
    {
        $rfq = $this->sentRfq();
        [$sweet] = $this->quotes($rfq);
        $this->actingAs($this->buyer)->post(route('purchasing.rfqs.reply', [$rfq, $sweet]), $this->reply($rfq, '54', '5'));
        $manager = User::factory()->create(['role_id' => (new class
        {
            public function make(): int
            {
                $role = Role::query()->create(['key' => 'rfq_only', 'name' => 'RFQ only', 'is_system' => false]);
                $role->permissions()->attach(Permission::query()->whereIn('key', ['purchasing.rfq.manage', 'purchasing.orders.view', 'purchasing.prices.view'])->pluck('id')->all());

                return $role->id;
            }
        })->make()]);

        $this->actingAs($manager)->post(route('purchasing.rfqs.award', $rfq), ['quote_id' => $sweet->id])->assertForbidden();
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'reply_by' => now()->addWeek()->toDateString(),
            'supplier_ids' => [$this->sweet->id, $this->visayas->id, $this->luzon->id],
            'lines' => [
                ['item_id' => $this->sugar->id, 'qty' => '6000', 'uom_id' => $this->sugar->base_uom_id],
                ['item_id' => $this->salt->id, 'qty' => '500', 'uom_id' => $this->salt->base_uom_id],
            ],
        ];
    }

    private function sentRfq(): Rfq
    {
        $service = app(RfqService::class);

        return $service->send($service->create($this->buyer, $this->payload()), $this->buyer);
    }

    /** @return array{RfqQuote, RfqQuote, RfqQuote} */
    private function quotes(Rfq $rfq): array
    {
        $quotes = $rfq->quotes()->orderBy('id')->get()->all();

        return [$quotes[0], $quotes[1], $quotes[2]];
    }

    /** @return array<string, mixed> */
    private function reply(Rfq $rfq, string $sugar, string $salt): array
    {
        $ids = $rfq->lines()->orderBy('id')->pluck('id')->all();

        return ['lines' => [
            ['rfq_line_id' => $ids[0], 'unit_price' => $sugar],
            ['rfq_line_id' => $ids[1], 'unit_price' => $salt],
        ]];
    }

    private function approvedRequest(): PurchaseRequest
    {
        $service = app(PurchaseRequestService::class);
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $service->submit($service->createDraft([], [
            ['item_id' => $this->sugar->id, 'qty' => '6000', 'uom_id' => $this->sugar->base_uom_id, 'est_unit_cost' => '54'],
            ['item_id' => $this->salt->id, 'qty' => '500', 'uom_id' => $this->salt->base_uom_id, 'est_unit_cost' => '5'],
        ], $clerk), $clerk);
        $approvals = app(ApprovalService::class);

        while ($step = ApprovalStep::query()->where('document_id', $request->id)->where('status', ApprovalStepStatus::Waiting)->first()) {
            $role = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($request->refresh(), User::factory()->withRole($role)->create(), null, $step);
        }

        return $request->refresh()->load('lines');
    }

    private function setFeature(PurchasingFeature $feature, bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), $feature->value => $on];
        $settings->save();
    }
}
