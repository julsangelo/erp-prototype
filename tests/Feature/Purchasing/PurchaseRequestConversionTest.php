<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\InventoryBootstrapper;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\PurchaseOrderService;
use App\Purchasing\PurchaseRequestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PurchaseRequestConversionTest extends TestCase
{
    use LazilyRefreshDatabase;

    private User $buyer;

    private Supplier $supplier;

    private Item $bottle;

    private Item $label;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());
        $this->buyer = User::factory()->withRole('buyer')->create();
        $this->supplier = Supplier::factory()->create();
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml', 'is_purchasable' => true]);
        $this->label = Item::factory()->create(['sku' => 'PK-0012', 'name' => 'Label 320 g', 'is_purchasable' => true]);
    }

    public function test_the_create_form_is_prefilled_from_the_open_lines_of_an_approved_request(): void
    {
        $department = Department::factory()->create();
        $request = $this->approvedRequest(department: $department);
        [$first, $second] = $request->lines->all();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create', ['request' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/form')
                ->where('prefill.request.number', $request->number)
                ->where('prefill.request.department_id', $department->id)
                ->where('prefill.supplier_id', null)
                ->has('prefill.lines', 2)
                ->where('prefill.lines.0.request_line_id', $first->id)
                ->where('prefill.lines.0.line_type', 'stock')
                ->where('prefill.lines.0.item_id', $this->bottle->id)
                ->where('prefill.lines.0.qty', '18000')
                ->where('prefill.lines.0.uom_id', $this->bottle->base_uom_id));

        $this->get(route('purchasing.orders.create', ['request' => $request->id, 'lines' => (string) $second->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('prefill.lines', 1)
                ->where('prefill.lines.0.request_line_id', $second->id));
    }

    public function test_the_price_comes_from_the_price_list_with_the_estimate_as_fallback(): void
    {
        $request = $this->approvedRequest();
        $this->price($this->bottle, '8.25');

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create', ['request' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('prefill.lines.0.unit_price', '8.5')
                ->where('prefill.lines.0.price_source', 'estimate'));

        $this->get(route('purchasing.orders.create', ['request' => $request->id, 'supplier_id' => $this->supplier->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('prefill.supplier_id', $this->supplier->id)
                ->where('prefill.lines.0.unit_price', '8.25')
                ->where('prefill.lines.0.price_source', 'price_list')
                ->where('prefill.lines.1.unit_price', '0.45')
                ->where('prefill.lines.1.price_source', 'estimate'));
    }

    public function test_a_request_line_cannot_be_ordered_twice_but_the_quantity_may_differ(): void
    {
        $request = $this->approvedRequest();
        [$first, $second] = $request->lines->all();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($first->id, $this->bottle, '10000')]))
            ->assertSessionHasNoErrors();

        $order = PurchaseOrder::query()->sole();
        $this->assertSame($first->id, $order->lines()->sole()->request_line_id);
        $this->assertSame('10000.0000', $order->lines()->sole()->qty_ordered);

        $this->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($first->id, $this->bottle, '500')]))
            ->assertSessionHasErrors('lines.0.request_line_id');
        $this->assertSame(1, PurchaseOrder::query()->count());

        $this->post(route('purchasing.orders.store'), $this->payload([
            $this->orderLine($second->id, $this->label, '1'),
            $this->orderLine($second->id, $this->label, '2'),
        ]))->assertSessionHasErrors('lines.1.request_line_id');

        $this->get(route('purchasing.orders.create', ['request' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('prefill.lines', 1)->where('prefill.lines.0.request_line_id', $second->id));
    }

    public function test_the_order_must_keep_the_item_of_the_request_line(): void
    {
        $request = $this->approvedRequest();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($request->lines[0]->id, $this->label, '5')]))
            ->assertSessionHasErrors('lines.0.item_id');
    }

    public function test_the_request_becomes_converted_when_every_line_is_ordered_and_returns_to_approved_on_cancel(): void
    {
        $request = $this->approvedRequest();
        [$first, $second] = $request->lines->all();
        $this->actingAs($this->buyer);

        $this->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($first->id, $this->bottle, '18000')]))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseRequestStatus::Approved, $request->refresh()->status);

        $this->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($second->id, $this->label, '20000')]))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseRequestStatus::Converted, $request->refresh()->status);

        $this->get(route('purchasing.requests.show', $request))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.create_po', false)
                ->has('request.orders', 2)
                ->where('request.lines.0.orders.0.number', PurchaseOrder::query()->orderBy('id')->firstOrFail()->number));
        $this->get(route('purchasing.requests.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data.0.orders', 2));

        $latest = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->post(route('purchasing.orders.cancel', $latest), ['reason' => 'Wrong supplier'])->assertSessionHasNoErrors();

        $this->assertSame(PurchaseRequestStatus::Approved, $request->refresh()->status);
        $this->get(route('purchasing.orders.create', ['request' => $request->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('prefill.lines', 1)->where('prefill.lines.0.request_line_id', $second->id));

        $this->get(route('purchasing.orders.show', PurchaseOrder::query()->orderBy('id')->firstOrFail()))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('order.requests.0.number', $request->number));
    }

    public function test_removing_a_converted_line_from_a_draft_order_reopens_the_request(): void
    {
        $request = $this->approvedRequest();
        $order = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload([
            $this->orderLine($request->lines[0]->id, $this->bottle, '18000'),
            $this->orderLine($request->lines[1]->id, $this->label, '20000'),
        ]));
        $this->assertSame(PurchaseRequestStatus::Converted, $request->refresh()->status);

        $this->actingAs($this->buyer)
            ->put(route('purchasing.orders.update', $order), $this->payload([
                [...$this->orderLine($request->lines[0]->id, $this->bottle, '18000'), 'id' => $order->lines[0]->id],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(PurchaseRequestStatus::Approved, $request->refresh()->status);
    }

    public function test_a_draft_or_pending_request_cannot_be_converted(): void
    {
        $draft = app(PurchaseRequestService::class)->createDraft([], $this->requestLines(), $this->buyer);
        $pending = app(PurchaseRequestService::class)->submit(
            app(PurchaseRequestService::class)->createDraft([], $this->requestLines(), $this->buyer),
            $this->buyer,
        );
        $this->actingAs($this->buyer);

        foreach ([$draft, $pending] as $request) {
            $this->get(route('purchasing.orders.create', ['request' => $request->id]))
                ->assertRedirectToRoute('purchasing.requests.show', $request);

            $this->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($request->lines[0]->id, $this->bottle, '1')]))
                ->assertSessionHasErrors('lines.0.request_line_id');
        }

        $this->assertSame(0, PurchaseOrder::query()->count());
        $this->assertSame(PurchaseRequestStatus::Draft, $draft->refresh()->status);
        $this->assertSame(PurchaseRequestStatus::ForApproval, $pending->refresh()->status);
    }

    public function test_conversion_needs_the_order_and_request_permissions(): void
    {
        $request = $this->approvedRequest();
        $head = User::factory()->withRole('department_head')->create();

        $this->actingAs($head)
            ->get(route('purchasing.orders.create', ['request' => $request->id]))
            ->assertForbidden();
        $this->post(route('purchasing.orders.store'), $this->payload([$this->orderLine($request->lines[0]->id, $this->bottle, '1')]))
            ->assertForbidden();
        $this->actingAs(User::factory()->withRole('warehouse_clerk')->create())
            ->get(route('purchasing.orders.create', ['request' => $request->id]))
            ->assertForbidden();

        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_an_unknown_request_is_a_404_and_without_a_request_the_form_is_blank(): void
    {
        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create', ['request' => 9999]))
            ->assertNotFound();
        $this->get(route('purchasing.orders.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page->missing('prefill'));
    }

    private function approvedRequest(?Department $department = null): PurchaseRequest
    {
        $service = app(PurchaseRequestService::class);
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $service->submit($service->createDraft(['department_id' => $department?->id], $this->requestLines(), $clerk), $clerk);
        $approvals = app(ApprovalService::class);

        while ($step = ApprovalStep::query()->where('document_id', $request->id)->where('status', ApprovalStepStatus::Waiting)->first()) {
            $role = $step->approver_role_id === null ? 'finance' : (string) Role::query()->whereKey($step->approver_role_id)->value('key');
            $approvals->approve($request->refresh(), User::factory()->withRole($role)->create(), null, $step);
        }

        return $request->refresh()->load('lines');
    }

    /** @return list<array<string, mixed>> */
    private function requestLines(): array
    {
        return [
            ['item_id' => $this->bottle->id, 'qty' => '18000', 'uom_id' => $this->bottle->base_uom_id, 'est_unit_cost' => '8.5'],
            ['item_id' => $this->label->id, 'qty' => '20000', 'uom_id' => $this->label->base_uom_id, 'est_unit_cost' => '0.45'],
        ];
    }

    /** @return array<string, mixed> */
    private function orderLine(int $requestLineId, Item $item, string $qty): array
    {
        return [
            'request_line_id' => $requestLineId,
            'line_type' => 'stock',
            'item_id' => $item->id,
            'qty' => $qty,
            'uom_id' => $item->base_uom_id,
            'unit_price' => '8.50',
            'vat_type' => 'vatable',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    private function payload(array $lines): array
    {
        return ['supplier_id' => $this->supplier->id, 'order_date' => now()->toDateString(), 'lines' => $lines];
    }

    private function price(Item $item, string $unitPrice): void
    {
        $row = new SupplierPrice([
            'item_id' => $item->id,
            'uom_id' => $item->base_uom_id,
            'min_qty' => '0',
            'unit_price' => $unitPrice,
            'valid_from' => now()->subMonth()->toDateString(),
        ]);
        $row->company_id = Company::current()->id;
        $row->supplier_id = $this->supplier->id;
        $row->save();
    }
}
