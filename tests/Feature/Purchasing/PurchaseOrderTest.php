<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\ItemType;
use App\Inventory\InventoryBootstrapper;
use App\Models\ActivityLog;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderRevision;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RevisionStatus;
use App\Purchasing\PurchaseOrderService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class PurchaseOrderTest extends TestCase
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
        $this->buyer = User::factory()->withRole('buyer')->create(['name' => 'J. Reyes']);
        $this->supplier = Supplier::factory()->create(['name' => 'Pacific Pack & Supply Inc.']);
        $this->bottle = Item::factory()->create(['sku' => 'PK-0010', 'name' => 'Glass bottle 320 ml']);
        $this->label = Item::factory()->create(['sku' => 'PK-0012', 'name' => 'Label, Banana ketchup 320 g']);
    }

    public function test_a_buyer_saves_a_draft_with_the_mockup_totals_and_a_pur_number(): void
    {
        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $order = PurchaseOrder::query()->sole();
        $year = now()->year;

        $this->assertSame("PUR-{$year}-0001", $order->number);
        $this->assertSame(PurchaseOrderStatus::Draft, $order->status);
        $this->assertSame($this->buyer->id, $order->buyer_id);
        $this->assertSame('227500.0000', $order->vatable_amount);
        $this->assertSame('27300.0000', $order->vat_amount);
        $this->assertSame('254800.0000', $order->total);
        $this->assertSame('2355.0000', $order->ewt_amount);
        $this->assertSame('252445.0000', $order->net_payable);
        $this->assertSame(['stock', 'stock', 'non_stock', 'service', 'asset'], $order->lines->map(fn (PurchaseOrderLine $line): string => $line->line_type->value)->all());
        $this->assertSame('rolls', $order->lines[2]->uom_label);
        $this->assertNull($order->lines[2]->uom_id);
        $this->assertSame('2.0000', $order->lines[3]->ewt_rate);
        $this->assertSame(1, ActivityLog::query()->where('event', 'purchase_order.created')->count());

        $second = app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());
        $this->assertSame("PUR-{$year}-0002", $second->number);
    }

    public function test_line_rules_are_enforced_per_line_type(): void
    {
        $service = Item::factory()->create(['type' => ItemType::Service]);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload([
                ['line_type' => 'stock', 'qty' => '5', 'unit_price' => '10'],
                ['line_type' => 'stock', 'item_id' => $service->id, 'qty' => '5', 'unit_price' => '10'],
                ['line_type' => 'non_stock', 'description' => 'Gloves', 'qty' => '5', 'unit_price' => '10'],
                ['line_type' => 'asset', 'description' => 'Applicator', 'qty' => '1', 'unit_price' => '10'],
                ['line_type' => 'service', 'qty' => '1', 'unit_price' => '10', 'expense_account' => '6420'],
            ]))
            ->assertSessionHasErrors(['lines.0.item_id', 'lines.1.item_id', 'lines.2.expense_account', 'lines.3.asset_class', 'lines.4.description']);

        $this->assertSame(0, PurchaseOrder::query()->count());
    }

    public function test_drafts_can_be_edited_and_submit_runs_the_approval_matrix_through_to_sent(): void
    {
        $order = $this->draft();
        $payload = $this->payload();
        $payload['lines'][0]['qty'] = '15000';
        $payload['lines'][0]['id'] = $order->lines[0]->id;

        $this->actingAs($this->buyer)
            ->put(route('purchasing.orders.update', $order), $payload)
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame('15000.0000', $order->lines[0]->qty_ordered);
        $this->assertSame('226240.0000', $order->total);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.submit', $order))->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->status);

        $steps = ApprovalStep::query()->where('document_id', $order->id)->orderBy('step')->get();
        $this->assertSame([Role::forKey('department_head')->id, Role::forKey('ops_head')->id], $steps->pluck('approver_role_id')->all());

        $this->approveAll($order);
        $order->refresh();

        $this->assertSame(PurchaseOrderStatus::Approved, $order->status);
        $this->assertNotNull($order->approved_at);
        $revision = PurchaseOrderRevision::query()->sole();
        $this->assertSame(1, $revision->revision);
        $this->assertSame(RevisionStatus::Approved, $revision->status);
        $this->assertCount(5, $revision->snapshot['lines']);
        $this->assertSame('226240.0000', $revision->snapshot['totals']['total']);
        $this->assertNotNull($revision->approved_by);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.send', $order))->assertSessionHasNoErrors();
        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::Sent, $order->status);
        $this->assertNotNull($order->sent_at);
        $this->assertTrue(ActivityLog::query()->where('event', 'purchase_order.sent')->exists());
    }

    public function test_submit_needs_a_draft_with_lines(): void
    {
        $order = $this->draft();
        $order->lines()->delete();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.submit', $order))
            ->assertSessionHasErrors('lines');

        $this->assertSame(PurchaseOrderStatus::Draft, $order->refresh()->status);
    }

    public function test_the_creator_can_never_approve_their_own_purchase_order(): void
    {
        $admin = User::factory()->admin()->create();
        $order = app(PurchaseOrderService::class)->createDraft($admin, $this->payload());
        app(PurchaseOrderService::class)->submit($order, $admin);
        $step = ApprovalStep::query()->where('document_id', $order->id)->where('step', 1)->sole();

        $this->actingAs($admin)
            ->post(route('purchasing.approvals.approve', $step))
            ->assertForbidden();

        $this->assertSame(ApprovalStepStatus::Waiting, $step->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->refresh()->status);

        $this->actingAs(User::factory()->withRole('department_head')->create())
            ->post(route('purchasing.approvals.approve', $step))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(ApprovalStepStatus::Approved, $step->refresh()->status);
    }

    public function test_a_rejected_order_returns_to_draft_with_the_comment_on_the_page(): void
    {
        $order = $this->submitted();
        $head = User::factory()->withRole('department_head')->create(['name' => 'R. Cruz']);
        $step = ApprovalStep::query()->where('document_id', $order->id)->where('step', 1)->sole();

        $this->actingAs($head)
            ->post(route('purchasing.approvals.reject', $step), ['comment' => 'Split the asset into its own PO.'])
            ->assertSessionHasNoErrors();

        $this->assertSame(PurchaseOrderStatus::Draft, $order->refresh()->status);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/show')
                ->where('rejection.comment', 'Split the asset into its own PO.')
                ->where('rejection.by', 'R. Cruz')
                ->where('can.update', true));
    }

    public function test_sent_orders_cannot_be_edited(): void
    {
        $order = $this->sent();

        $this->actingAs($this->buyer)
            ->put(route('purchasing.orders.update', $order), $this->payload())
            ->assertSessionHasErrors(['document' => PurchaseOrderService::SENT_EDIT_MESSAGE]);

        $this->assertSame('254800.0000', $order->refresh()->total);
    }

    public function test_an_amendment_is_a_new_revision_approved_on_the_new_total_and_applied_only_then(): void
    {
        $order = $this->sent();
        $payload = $this->amendPayload($order);
        $payload['lines'][0]['qty'] = '140000';
        $payload['change_note'] = 'More bottles for the Q1 run';

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasNoErrors();

        $order->refresh();
        $revision = PurchaseOrderRevision::query()->where('revision', 2)->sole();
        $this->assertSame(RevisionStatus::ForApproval, $revision->status);
        $this->assertSame('More bottles for the Q1 run', $revision->change_note);
        $this->assertSame('1416240.0000', $revision->snapshot['totals']['total']);

        // Nothing changes on the order until the amendment is approved.
        $this->assertSame(1, $order->revision);
        $this->assertSame(2, $order->pending_revision);
        $this->assertSame(PurchaseOrderStatus::Sent, $order->status);
        $this->assertSame('18000.0000', $order->lines[0]->qty_ordered);
        $this->assertSame('254800.0000', $order->total);

        // The new total (over 1M) picks the ops head + finance band.
        $this->assertSame('1416240.0000', $order->approvalAmount());
        $steps = ApprovalStep::query()->where('document_id', $order->id)->where('revision', 2)->orderBy('step')->get();
        $this->assertSame([Role::forKey('ops_head')->id, Role::forKey('finance')->id], $steps->pluck('approver_role_id')->all());

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasErrors('document');

        $this->approveAll($order);
        $order->refresh();

        $this->assertSame(2, $order->revision);
        $this->assertNull($order->pending_revision);
        $this->assertSame(PurchaseOrderStatus::Sent, $order->status);
        $this->assertSame('140000.0000', $order->lines[0]->qty_ordered);
        $this->assertSame('1416240.0000', $order->total);
        $this->assertSame(RevisionStatus::Approved, $revision->refresh()->status);
        $this->assertNotNull($revision->approved_by);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.revision', 2)
                ->has('revisions', 2)
                ->where('revisions.0.revision', 2)
                ->where('revisions.0.summary', 'Glass bottle 320 ml qty 18,000 → 140,000')
                ->where('revisions.1.summary', 'first approval'));
    }

    public function test_a_rejected_amendment_leaves_the_order_unchanged(): void
    {
        $order = $this->sent();
        $payload = $this->amendPayload($order);
        $payload['lines'][1]['unit_price'] = '0.60';

        $this->actingAs($this->buyer)->post(route('purchasing.orders.amend', $order), $payload)->assertSessionHasNoErrors();

        $step = ApprovalStep::query()->where('document_id', $order->id)->where('revision', 2)->where('step', 1)->sole();
        $this->actingAs(User::factory()->withRole('department_head')->create())
            ->post(route('purchasing.approvals.reject', $step), ['comment' => 'Price is above the quote.'])
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(1, $order->revision);
        $this->assertNull($order->pending_revision);
        $this->assertSame('0.450000', $order->lines[1]->unit_price);
        $this->assertSame('254800.0000', $order->total);
        $this->assertSame(RevisionStatus::Rejected, PurchaseOrderRevision::query()->where('revision', 2)->sole()->status);

        // A later amendment takes the next revision number.
        $this->actingAs($this->buyer)->post(route('purchasing.orders.amend', $order), $this->amendPayload($order))->assertSessionHasNoErrors();
        $this->assertSame(3, $order->refresh()->pending_revision);
    }

    public function test_received_lines_cannot_be_cut_below_receipt_or_removed_in_an_amendment(): void
    {
        $order = $this->sent();
        $order->lines[0]->forceFill(['qty_received' => '12000'])->save();
        $payload = $this->amendPayload($order);
        $payload['lines'][0]['qty'] = '10000';

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasErrors('lines.0.qty');

        $payload = $this->amendPayload($order);
        array_shift($payload['lines']);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasErrors('lines');

        $this->assertSame(0, PurchaseOrderRevision::query()->where('revision', '>', 1)->count());
    }

    public function test_cancel_needs_a_reason_and_is_refused_once_anything_is_received(): void
    {
        $order = $this->submitted();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.cancel', $order), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.cancel', $order), ['reason' => 'Supplier cannot deliver before the run.'])
            ->assertSessionHasNoErrors();

        $order->refresh();
        $this->assertSame(PurchaseOrderStatus::Cancelled, $order->status);
        $this->assertSame('Supplier cannot deliver before the run.', $order->void_reason);
        $this->assertSame($this->buyer->id, $order->cancelled_by);
        $this->assertSame(0, ApprovalStep::query()->where('document_id', $order->id)->whereIn('status', ['waiting', 'pending'])->count());

        $received = $this->sent();
        $received->lines[0]->forceFill(['qty_received' => '100'])->save();

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.cancel', $received), ['reason' => 'Too late'])
            ->assertSessionHasErrors(['document' => PurchaseOrderService::RECEIVED_CANCEL_MESSAGE]);

        $this->assertSame(PurchaseOrderStatus::Sent, $received->refresh()->status);
    }

    public function test_stock_lines_are_refused_and_hidden_when_the_feature_is_off(): void
    {
        $this->setFeature(PurchasingFeature::StockLines, false);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), $this->payload())
            ->assertSessionHasErrors(['lines.0.line_type', 'lines.1.line_type']);

        $this->assertSame(0, PurchaseOrder::query()->count());

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.create'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/form')
                ->where('options.lineTypes', [
                    ['value' => 'non_stock', 'label' => 'Non-stock'],
                    ['value' => 'service', 'label' => 'Service'],
                    ['value' => 'asset', 'label' => 'Asset'],
                ]));
    }

    public function test_currency_is_forced_to_pesos_unless_multi_currency_is_on(): void
    {
        $payload = [...$this->payload(), 'currency' => 'USD', 'fx_rate' => '56.20'];

        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $payload)->assertSessionHasNoErrors();
        $order = PurchaseOrder::query()->sole();
        $this->assertSame('PHP', $order->currency);
        $this->assertSame('1.000000', $order->fx_rate);

        $this->setFeature(PurchasingFeature::MultiCurrency, true);

        $this->actingAs($this->buyer)->post(route('purchasing.orders.store'), $payload)->assertSessionHasNoErrors();
        $usd = PurchaseOrder::query()->latest('id')->firstOrFail();
        $this->assertSame('USD', $usd->currency);
        $this->assertSame('56.200000', $usd->fx_rate);

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.store'), [...$payload, 'fx_rate' => null])
            ->assertSessionHasErrors('fx_rate');
    }

    public function test_index_lists_orders_with_kpis_filters_and_csv_export(): void
    {
        $draft = $this->draft();
        $sent = $this->sent();
        $other = Supplier::factory()->create(['name' => 'Sweet Co']);
        app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload([
            ['line_type' => 'service', 'description' => 'Pest control', 'expense_account' => '6500', 'qty' => '1', 'unit_price' => '30000', 'uom_label' => 'job'],
        ], $other->id));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index', ['supplier' => $this->supplier->id]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/index')
                ->has('orders.data', 2)
                ->where('orders.data.0.number', $sent->number)
                ->where('orders.data.0.total', '254,800.00')
                ->where('orders.data.0.line_types', 'Stock, Non-stock, Service, Asset')
                ->where('orders.data.0.received', '0%')
                ->where('kpis.open_count', 1)
                ->where('kpis.open_value', '254,800.00')
                ->where('statusTabs.0.count', 2));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index', ['line_type' => 'service', 'search' => 'Pest']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('orders.data', 1)->where('orders.data.0.supplier', 'Sweet Co'));

        $csv = $this->actingAs($this->buyer)->get(route('purchasing.orders.export', ['status' => 'draft']))->assertOk()->streamedContent();
        $this->assertStringContainsString($draft->number, $csv);
        $this->assertStringNotContainsString($sent->number, $csv);
    }

    public function test_show_and_form_pages_render(): void
    {
        $order = $this->sent();

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/show')
                ->where('order.number', $order->number)
                ->where('order.totals.net_payable', '252,445.00')
                ->where('order.totals.ewt_note', '1% goods, 2% service')
                ->has('order.lines', 5)
                ->where('order.lines.3.receipt', 'Waiting for acceptance')
                ->where('steps.3.state', 'current')
                ->where('can.amend', true)
                ->where('can.update', false));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.edit', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/orders/form')
                ->where('mode', 'amend')
                ->where('order.next_revision', 2)
                ->has('order.lines', 5));

        $draft = $this->draft();
        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.edit', $draft))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('mode', 'edit'));
    }

    /** @param array<string, mixed>|null $lines */
    private function payload(?array $lines = null, ?int $supplierId = null): array
    {
        return [
            'supplier_id' => $supplierId ?? $this->supplier->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addWeek()->toDateString(),
            'lines' => $lines ?? [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '18000', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'stock', 'item_id' => $this->label->id, 'qty' => '20000', 'uom_id' => $this->label->base_uom_id, 'unit_price' => '0.45', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'non_stock', 'description' => 'Shrink film roll', 'expense_account' => '6150 Factory supplies', 'qty' => '10', 'uom_label' => 'rolls', 'unit_price' => '1250', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'service', 'description' => 'Label artwork revision', 'expense_account' => '6420 Design services', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '8000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC160'],
                ['line_type' => 'asset', 'description' => 'Handheld label applicator', 'asset_class' => 'Equipment', 'qty' => '1', 'uom_label' => 'unit', 'unit_price' => '45000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
            ],
        ];
    }

    /** The order's current lines as an amendment payload (ids kept). */
    private function amendPayload(PurchaseOrder $order): array
    {
        $payload = $this->payload();

        foreach ($order->lines()->get() as $position => $line) {
            $payload['lines'][$position]['id'] = $line->id;
        }

        return $payload;
    }

    private function draft(): PurchaseOrder
    {
        return app(PurchaseOrderService::class)->createDraft($this->buyer, $this->payload());
    }

    private function submitted(): PurchaseOrder
    {
        return app(PurchaseOrderService::class)->submit($this->draft(), $this->buyer);
    }

    private function sent(): PurchaseOrder
    {
        $order = $this->submitted();
        $this->approveAll($order);

        return app(PurchaseOrderService::class)->send($order->refresh(), $this->buyer)->refresh();
    }

    /** Approve every waiting step with a fresh user of the step's role. */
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
