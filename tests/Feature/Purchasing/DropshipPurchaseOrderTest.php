<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\InventoryBootstrapper;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\PurchaseOrderService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class DropshipPurchaseOrderTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private Supplier $supplier;

    private Item $bottle;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->supplier = Supplier::factory()->create();
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml']);
        $this->setFeature(PurchasingFeature::Dropship, true);
    }

    public function test_a_buyer_saves_a_drop_ship_order_with_the_customer_block(): void
    {
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertSessionHasNoErrors();

        $order = PurchaseOrder::query()->sole();
        $this->assertTrue($order->is_dropship);
        $this->assertSame('Mercado Foods Inc.', $order->dropship_customer_name);
        $this->assertSame('Ana Lim', $order->dropship_contact);
        $this->assertSame('0917 555 0101', $order->dropship_phone);
        $this->assertSame("12 Rizal Ave\nCebu City", $order->dropship_address);
        $this->assertSame('MF-PO-88', $order->dropship_customer_ref);
        $this->assertNull($order->dropship_sales_order_id);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.dropship.customer_name', 'Mercado Foods Inc.')
                ->where('order.dropship.customer_ref', 'MF-PO-88'));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.edit', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.is_dropship', true)
                ->where('order.dropship_address', "12 Rizal Ave\nCebu City"));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('orders.data.0.is_dropship', true));
    }

    public function test_a_regular_order_has_no_drop_ship_details_even_if_fields_are_sent(): void
    {
        $payload = [...$this->payload(), 'is_dropship' => false];

        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $payload)->assertSessionHasNoErrors();

        $order = PurchaseOrder::query()->sole();
        $this->assertFalse($order->is_dropship);
        $this->assertNull($order->dropship_customer_name);
        $this->assertNull($order->dropship_address);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('order.dropship', null));
    }

    public function test_customer_name_and_address_are_required_for_a_drop_ship_order(): void
    {
        $payload = [...$this->payload(), 'dropship_customer_name' => '  ', 'dropship_address' => null];

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $payload)
            ->assertSessionHasErrors(['dropship_customer_name', 'dropship_address']);

        $this->assertSame(0, PurchaseOrder::query()->count());

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), [...$this->payload(), 'dropship_contact' => str_repeat('x', 151)])
            ->assertSessionHasErrors('dropship_contact');
    }

    public function test_drop_ship_orders_take_stock_lines_only(): void
    {
        $lines = [
            ...$this->payload()['lines'],
            ['line_type' => 'service', 'description' => 'Freight', 'expense_account' => '6420 Services', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '500', 'vat_type' => 'vatable'],
        ];

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload($lines))
            ->assertSessionHasErrors(['lines.1.line_type']);

        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_with_the_toggle_off_drop_ship_is_refused_and_hidden(): void
    {
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());
        $this->setFeature(PurchasingFeature::Dropship, false);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertSessionHasErrors('is_dropship');
        $this->assertSame(1, PurchaseOrder::query()->count());

        $this->actingAs($this->buyer)
            ->put(route('purchasing.orders.update', $order), $this->payload())
            ->assertSessionHasErrors('is_dropship');

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('order.dropship', null));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.edit', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('order.is_dropship')
                ->missing('order.dropship_customer_name'));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('orders.data.0.is_dropship', false));

        // A save that leaves the flag out (the form does while the toggle is off) keeps the stored details.
        $keep = $this->payload();
        unset($keep['is_dropship']);
        $this->actingAs($this->buyer)->put(route('purchasing.orders.update', $order), $keep)->assertSessionHasNoErrors();
        $this->assertTrue($order->refresh()->is_dropship);
        $this->assertSame('Mercado Foods Inc.', $order->dropship_customer_name);
    }

    public function test_an_amendment_keeps_and_can_change_the_drop_ship_fields(): void
    {
        $order = $this->sent();
        $payload = $this->payload();
        $payload['lines'][0]['id'] = $order->lines()->firstOrFail()->id;
        $payload['dropship_address'] = '99 New Road, Davao';
        $payload['dropship_customer_ref'] = 'MF-PO-99';
        $payload['change_note'] = 'Customer moved';

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame("12 Rizal Ave\nCebu City", $order->dropship_address);
        $revision = $order->revisions()->where('revision', 2)->firstOrFail();
        $this->assertTrue($revision->snapshot['header']['is_dropship']);
        $this->assertSame('99 New Road, Davao', $revision->snapshot['header']['dropship_address']);

        $this->approveAll($order);
        $order->refresh();

        $this->assertSame(2, $order->revision);
        $this->assertTrue($order->is_dropship);
        $this->assertSame('99 New Road, Davao', $order->dropship_address);
        $this->assertSame('MF-PO-99', $order->dropship_customer_ref);
        $this->assertSame('Mercado Foods Inc.', $order->dropship_customer_name);

        // An amendment cannot add a non-stock line to a drop-ship order either.
        $bad = $this->payload([
            ['id' => $order->lines()->firstOrFail()->id, ...$this->payload()['lines'][0]],
            ['line_type' => 'non_stock', 'description' => 'Pallet', 'expense_account' => '6150 Supplies', 'qty' => '1', 'uom_label' => 'pc', 'unit_price' => '10', 'vat_type' => 'vatable'],
        ]);
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $bad)
            ->assertSessionHasErrors('lines.1.line_type');
    }

    public function test_the_drop_ship_flag_cannot_flip_once_goods_were_received_or_delivered(): void
    {
        // A drop-ship order with a delivered qty cannot become a regular order.
        $order = $this->sent();
        $line = $order->lines()->firstOrFail();
        $line->forceFill(['qty_received' => '10'])->save();
        $payload = $this->payload();
        $payload['lines'][0]['id'] = $line->id;
        $payload['is_dropship'] = false;

        $this->actingAs($this->buyer)->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasErrors(['is_dropship' => "Deliveries to the customer were already confirmed on {$order->number}, so it stays a drop-ship order."]);
        $this->assertNull($order->refresh()->pending_revision);

        // A regular order with received goods cannot become drop-ship.
        $service = app(PurchaseOrderService::class);
        $regular = $service->submit($service->createDraft($this->buyer, [...$this->payload(), 'is_dropship' => false]), $this->buyer);
        $this->approveAll($regular);
        $regular = $service->send($regular->refresh(), $this->buyer)->refresh();
        $this->assertFalse($regular->is_dropship);
        $regularLine = $regular->lines()->firstOrFail();
        $regularLine->forceFill(['qty_received' => '5'])->save();
        $payload = $this->payload();
        $payload['lines'][0]['id'] = $regularLine->id;

        $this->actingAs($this->buyer)->post(route('purchasing.orders.amend', $regular), $payload)
            ->assertSessionHasErrors(['is_dropship' => "Goods were already received on {$regular->number}, so it cannot become a drop-ship order."]);
        $this->assertFalse($regular->refresh()->is_dropship);
    }

    public function test_an_amendment_raised_before_a_receipt_cannot_flip_the_flag_when_approved_after_it(): void
    {
        $order = $this->sent();
        $line = $order->lines()->firstOrFail();
        $payload = $this->payload();
        $payload['lines'][0]['id'] = $line->id;
        $payload['is_dropship'] = false;
        $this->actingAs($this->buyer)->post(route('purchasing.orders.amend', $order), $payload)->assertSessionHasNoErrors();

        $line->forceFill(['qty_received' => '10'])->save();

        try {
            $this->approveAll($order);
            $this->fail('The amendment switched a delivered drop-ship order to regular receiving.');
        } catch (DocumentStateException $exception) {
            $this->assertSame('is_dropship', $exception->field());
        }

        $this->assertTrue($order->refresh()->is_dropship);
    }

    public function test_only_people_who_may_create_orders_can_save_a_drop_ship_order(): void
    {
        $viewer = User::factory()->withRole('viewer')->create();

        $this->actingAs($viewer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertForbidden();

        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    /** @param list<array<string, mixed>>|null $lines */
    private function payload(?array $lines = null): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addWeek()->toDateString(),
            'is_dropship' => true,
            'dropship_customer_name' => 'Mercado Foods Inc.',
            'dropship_contact' => 'Ana Lim',
            'dropship_phone' => '0917 555 0101',
            'dropship_address' => "12 Rizal Ave\nCebu City",
            'dropship_customer_ref' => 'MF-PO-88',
            'lines' => $lines ?? [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '100', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable'],
            ],
        ];
    }

    private function sent(): PurchaseOrder
    {
        $service = app(PurchaseOrderService::class);
        $order = $service->submit($service->createDraft($this->buyer, $this->payload()), $this->buyer);
        $this->approveAll($order);

        $order = $service->send($order->refresh(), $this->buyer)->refresh();
        $this->assertSame(PurchaseOrderStatus::Sent, $order->status);

        return $order;
    }

    private function approveAll(PurchaseOrder $order): void
    {
        $approvals = app(ApprovalService::class);

        while (($step = ApprovalStep::query()->where('document_id', $order->id)->where('status', ApprovalStepStatus::Waiting)->first()) !== null) {
            $role = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($order->refresh(), User::factory()->withRole($role)->create(), null, $step);
        }
    }

    private function setFeature(PurchasingFeature $feature, bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), $feature->value => $on];
        $settings->save();
    }
}
