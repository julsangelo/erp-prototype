<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\InventoryBootstrapper;
use App\Models\ApprovalStep;
use App\Models\BlanketAgreement;
use App\Models\BlanketAgreementLine;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\User;
use App\Purchasing\AgreementCallOffs;
use App\Purchasing\BlanketAgreementService;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\BlanketAgreementStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\ReceivingService;
use App\Purchasing\SupplierPriceResolver;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class BlanketAgreementTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private Supplier $supplier;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->supplier = Supplier::factory()->create();
        $this->item = Item::factory()->create(['sku' => 'RM-0002', 'name' => 'Saba banana puree', 'is_purchasable' => true]);
    }

    public function test_an_agreement_is_edited_as_a_draft_then_activated_and_closed_with_a_reason(): void
    {
        $this->actingAs($this->buyer)
            ->post(route('purchasing.agreements.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $agreement = BlanketAgreement::query()->sole();
        $this->assertMatchesRegularExpression('/^BA-\d{4}-0001$/', $agreement->number);
        $this->assertSame(BlanketAgreementStatus::Draft, $agreement->status);
        $this->assertSame('0.0000', $agreement->lines()->sole()->qty_called_off);

        $changed = $this->payload();
        $changed['lines'][0]['unit_price'] = '65';
        $this->put(route('purchasing.agreements.update', $agreement), $changed)->assertSessionHasNoErrors();
        $this->assertSame('65.000000', $agreement->lines()->sole()->unit_price);

        $this->post(route('purchasing.agreements.activate', $agreement))->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame(BlanketAgreementStatus::Active, $agreement->status);
        $this->assertSame($this->buyer->id, $agreement->activated_by);

        $this->put(route('purchasing.agreements.update', $agreement), $this->payload())->assertSessionHasErrors('document');
        $this->post(route('purchasing.agreements.activate', $agreement))->assertSessionHasErrors('document');
        $this->post(route('purchasing.agreements.close', $agreement), ['reason' => ''])->assertSessionHasErrors('reason');

        $this->post(route('purchasing.agreements.close', $agreement), ['reason' => 'Supplier closed the plant.'])->assertSessionHasNoErrors();
        $agreement->refresh();
        $this->assertSame(BlanketAgreementStatus::Closed, $agreement->status);
        $this->assertSame('Supplier closed the plant.', $agreement->close_reason);
        $this->assertSame('65.000000', $agreement->lines()->sole()->unit_price);
    }

    public function test_a_call_off_takes_the_agreement_price_and_respects_the_minimum_and_the_overrun_cap(): void
    {
        $line = $this->activeAgreement();

        // The price typed on the form is overruled.
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->orderPayload($line, '100', '1'))
            ->assertSessionHasNoErrors();
        $order = PurchaseOrder::query()->sole();
        $this->assertSame($line->id, $order->lines()->sole()->agreement_line_id);
        $this->assertSame('66.000000', $order->lines()->sole()->unit_price);
        $this->assertSame('6600.0000', $order->lines()->sole()->amount);

        $this->post(route('purchasing.orders.store'), $this->orderPayload($line, '5', '66'))->assertSessionHasErrors('lines.0.qty');
        // 1000 agreed + 5% over-run = 1050 at most.
        $this->post(route('purchasing.orders.store'), $this->orderPayload($line, '1051', '66'))->assertSessionHasErrors('lines.0.qty');
        $this->post(route('purchasing.orders.store'), $this->orderPayload($line, '1050', '66'))->assertSessionHasNoErrors();
        $this->assertSame(2, PurchaseOrder::query()->count());
    }

    public function test_a_call_off_must_match_the_supplier_item_unit_and_currency_of_an_active_agreement(): void
    {
        $line = $this->activeAgreement();
        $other = Supplier::factory()->create();
        $post = fn (array $payload) => $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $payload);

        $post([...$this->orderPayload($line, '100', '66'), 'supplier_id' => $other->id])->assertSessionHasErrors('lines.0.agreement_line_id');

        $elsewhere = $this->orderPayload($line, '100', '66');
        $elsewhere['lines'][0]['item_id'] = Item::factory()->create(['is_purchasable' => true])->id;
        $elsewhere['lines'][0]['uom_id'] = null;
        $post($elsewhere)->assertSessionHasErrors('lines.0.agreement_line_id');

        $draft = $this->orderPayload($line, '100', '66');
        $draft['lines'][0]['agreement_line_id'] = 999999;
        $post($draft)->assertSessionHasErrors('lines.0.agreement_line_id');

        app(BlanketAgreementService::class)->close($line->agreement, $this->buyer, 'Done.');
        $post($this->orderPayload($line, '100', '66'))->assertSessionHasErrors('lines.0.agreement_line_id');
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_qty_called_off_follows_approval_amendments_by_delta_and_cancellation(): void
    {
        $line = $this->activeAgreement();
        $orders = app(PurchaseOrderService::class);
        $order = $orders->createDraft($this->buyer, $this->orderPayload($line, '100', '66'));
        $called = fn (): string => $line->refresh()->qty_called_off;

        $this->assertSame('0.0000', $called());
        $orders->submit($order, $this->buyer);
        $this->assertSame('0.0000', $called());
        $this->approveAll($order);
        $this->assertSame('100.0000', $called());

        $orders->send($order->refresh(), $this->buyer);
        $amend = fn (string $qty) => [...$this->orderPayload($line, $qty, '66'), 'lines' => [[...$this->orderPayload($line, $qty, '66')['lines'][0], 'id' => $order->lines()->value('id')]]];

        $orders->amend($order->refresh(), $this->buyer, $amend('250'), null);
        $this->assertSame('100.0000', $called());
        $this->approveAll($order);
        $this->assertSame('250.0000', $called());
        $this->assertSame('250.0000', $order->lines()->sole()->qty_ordered);

        $orders->amend($order->refresh(), $this->buyer, $amend('120'), null);
        $this->approveAll($order);
        $this->assertSame('120.0000', $called());

        $orders->cancel($order->refresh(), $this->buyer, 'Supplier cannot deliver.');
        $this->assertSame('0.0000', $called());
    }

    public function test_cancelling_a_draft_or_unapproved_order_leaves_qty_called_off_alone(): void
    {
        $line = $this->activeAgreement();
        $orders = app(PurchaseOrderService::class);
        $order = $orders->createDraft($this->buyer, $this->orderPayload($line, '100', '66'));
        $orders->cancel($order, $this->buyer, 'Changed my mind.');

        $this->assertSame('0.0000', $line->refresh()->qty_called_off);
    }

    public function test_the_cap_is_checked_again_when_the_order_is_approved(): void
    {
        $line = $this->activeAgreement();
        $orders = app(PurchaseOrderService::class);
        $first = $orders->createDraft($this->buyer, $this->orderPayload($line, '600', '66'));
        $second = $orders->createDraft($this->buyer, $this->orderPayload($line, '600', '66'));
        $orders->submit($first, $this->buyer);
        $orders->submit($second, $this->buyer);

        $this->approveAll($first);
        $this->assertSame('600.0000', $line->refresh()->qty_called_off);

        try {
            $this->approveAll($second);
            $this->fail('The second approval should be refused.');
        } catch (DocumentStateException) {
            // Over the 1,050 cap together.
        }

        $this->assertSame('600.0000', $line->refresh()->qty_called_off);
        $this->assertNull($second->refresh()->approved_at);
    }

    public function test_the_resolver_prefers_an_active_in_date_agreement_over_the_price_list(): void
    {
        $line = $this->activeAgreement();
        $this->listPrice('68.50');
        $resolver = app(SupplierPriceResolver::class);
        $resolve = fn (string $qty, string $date = 'today') => $resolver->resolve($this->supplier, $this->item, $this->item->baseUom, $qty, CarbonImmutable::parse($date));

        $this->assertSame(['unit_price' => '66.000000', 'source' => 'agreement', 'agreement_line_id' => $line->id], $resolve('600'));
        // Below the minimum call-off, over the cap, or outside the dates: back to the list.
        $this->assertSame('price_list', $resolve('5')['source'] ?? null);
        $this->assertSame('price_list', $resolve('2000')['source'] ?? null);
        $this->assertSame('price_list', $resolve('600', '2030-01-01')['source'] ?? null);

        $this->setFeature(false);
        $this->assertSame('price_list', $resolve('600')['source'] ?? null);

        $this->setFeature(true);
        app(BlanketAgreementService::class)->close($line->agreement, $this->buyer, 'Done.');
        $this->assertSame('price_list', $resolve('600')['source'] ?? null);
    }

    public function test_the_po_form_offers_the_agreement_and_hides_it_when_the_feature_is_off(): void
    {
        $line = $this->activeAgreement();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('options.agreements', 1)
                ->where('options.agreements.0.id', $line->id)
                ->where('options.agreements.0.supplier_id', $this->supplier->id)
                ->where('options.agreements.0.item_id', $this->item->id)
                ->where('options.agreements.0.unit_price', '66'));

        $this->setFeature(false);
        $this->get(route('purchasing.orders.create'))->assertInertia(fn (AssertableInertia $page) => $page->has('options.agreements', 0));
        $this->post(route('purchasing.orders.store'), $this->orderPayload($line, '100', '66'))->assertSessionHasErrors('lines.0.agreement_line_id');
        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_the_order_page_links_the_agreement_and_the_agreement_lists_its_call_offs(): void
    {
        $line = $this->activeAgreement();
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->orderPayload($line, '100', '66'));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('order.agreements.0.number', $line->agreement->number));

        $this->get(route('purchasing.agreements.show', $line->agreement))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/agreements/show')
                ->where('agreement.lines.0.remaining', '1050')
                ->where('agreement.call_offs.0.order_number', $order->number)
                ->where('agreement.call_offs.0.qty', '100'));
    }

    public function test_the_feature_toggle_hides_and_refuses_the_screens(): void
    {
        $line = $this->activeAgreement();
        $this->setFeature(false);

        $this->actingAs($this->buyer)->get(route('purchasing.agreements.index'))->assertNotFound();
        $this->get(route('purchasing.agreements.create'))->assertNotFound();
        $this->get(route('purchasing.agreements.show', $line->agreement))->assertNotFound();
        $this->post(route('purchasing.agreements.activate', $line->agreement))->assertNotFound();
        $this->get(route('purchasing.orders.index'))->assertInertia(fn (AssertableInertia $page) => $page->where('purchasing.features.blanket_agreements', false));
    }

    public function test_prices_are_masked_without_the_prices_permission_and_read_access_needs_a_key(): void
    {
        $line = $this->activeAgreement();
        $viewer = User::factory()->withRole('viewer')->create();

        $this->actingAs($viewer)
            ->get(route('purchasing.agreements.show', $line->agreement))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.view_prices', false)
                ->where('agreement.lines.0.unit_price', null)
                ->where('agreement.lines.0.qty_agreed', '1000'));
        $this->get(route('purchasing.agreements.create'))->assertForbidden();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.agreements.show', $line->agreement))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('agreement.lines.0.unit_price', '66'));

        $this->actingAs(User::factory()->withRole('warehouse_clerk')->create())
            ->get(route('purchasing.agreements.index'))
            ->assertForbidden();
    }

    public function test_closing_or_cancelling_a_part_received_order_releases_only_the_undelivered_qty(): void
    {
        $line = $this->activeAgreement();
        $orders = app(PurchaseOrderService::class);
        $order = $orders->createDraft($this->buyer, $this->orderPayload($line, '100', '66'));
        $orders->submit($order, $this->buyer);
        $this->approveAll($order);
        $orders->send($order->refresh(), $this->buyer);
        $order->lines()->update(['qty_received' => '40']);
        $order->refresh();
        $order->status = PurchaseOrderStatus::PartiallyReceived;
        $order->save();

        // A cancel gives back only what was never delivered (the service refuses part-received orders; the hook is exercised directly).
        app(AgreementCallOffs::class)->onCancelled($order);
        $this->assertSame('40.0000', $line->refresh()->qty_called_off);

        $line->qty_called_off = '100.0000';
        $line->save();
        app(ReceivingService::class)->close($order->refresh(), $this->buyer, 'Supplier short-shipped.');
        $this->assertSame('40.0000', $line->refresh()->qty_called_off);
        $this->assertSame(PurchaseOrderStatus::Closed, $order->refresh()->status);
    }

    public function test_approval_is_refused_when_the_agreement_has_run_out_of_dates(): void
    {
        $line = $this->activeAgreement();
        $orders = app(PurchaseOrderService::class);
        $order = $orders->createDraft($this->buyer, $this->orderPayload($line, '100', '66'));
        $orders->submit($order, $this->buyer);
        BlanketAgreement::query()->whereKey($line->agreement_id)->update(['valid_to' => now()->subDay()->toDateString()]);

        try {
            $this->approveAll($order);
            $this->fail('Approval should be refused after valid_to.');
        } catch (DocumentStateException $exception) {
            $this->assertStringContainsString('is not valid on', $exception->getMessage());
        }

        $this->assertSame('0.0000', $line->refresh()->qty_called_off);
        $this->assertNull($order->refresh()->approved_at);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'valid_from' => now()->subMonth()->toDateString(),
            'valid_to' => now()->addYear()->toDateString(),
            'lines' => [[
                'item_id' => $this->item->id,
                'uom_id' => $this->item->base_uom_id,
                'qty_agreed' => '1000',
                'unit_price' => '66',
                'min_call_off_qty' => '10',
                'overrun_pct' => '5',
            ]],
        ];
    }

    private function activeAgreement(): BlanketAgreementLine
    {
        $service = app(BlanketAgreementService::class);
        $agreement = $service->activate($service->create($this->buyer, $this->payload()), $this->buyer);

        return $agreement->lines()->sole();
    }

    /** @return array<string, mixed> */
    private function orderPayload(BlanketAgreementLine $line, string $qty, string $price): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'lines' => [[
                'agreement_line_id' => $line->id,
                'line_type' => 'stock',
                'item_id' => $this->item->id,
                'qty' => $qty,
                'uom_id' => $this->item->base_uom_id,
                'unit_price' => $price,
                'vat_type' => 'vatable',
            ]],
        ];
    }

    private function listPrice(string $unitPrice): void
    {
        $row = new SupplierPrice([
            'item_id' => $this->item->id,
            'uom_id' => $this->item->base_uom_id,
            'min_qty' => '0',
            'unit_price' => $unitPrice,
            'valid_from' => now()->subMonth()->toDateString(),
        ]);
        $row->company_id = Company::current()->id;
        $row->supplier_id = $this->supplier->id;
        $row->save();
    }

    private function approveAll(PurchaseOrder $order): void
    {
        $approvals = app(ApprovalService::class);

        while (($step = ApprovalStep::query()->where('document_id', $order->id)->where('status', ApprovalStepStatus::Waiting)->first()) !== null) {
            $role = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($order->refresh(), User::factory()->withRole($role)->create(), null, $step);
        }
    }

    private function setFeature(bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::BlanketAgreements->value => $on];
        $settings->save();
    }
}
