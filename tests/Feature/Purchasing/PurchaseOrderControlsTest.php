<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\InventoryBootstrapper;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Item;
use App\Models\Permission;
use App\Models\PurchaseOrder;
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
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\TestCase;

/**
 * Segregation of duties, price visibility and approval-state safeguards of purchase orders.
 */
class PurchaseOrderControlsTest extends TestCase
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
        $this->bottle = Item::factory()->create(['name' => 'Glass bottle 320 ml']);
        $this->label = Item::factory()->create(['name' => 'Label 320 g']);
    }

    public function test_an_admin_who_submits_a_buyers_draft_cannot_approve_it(): void
    {
        $admin = User::factory()->admin()->create();
        $order = $this->orders()->createDraft($this->buyer, $this->payload());
        $this->orders()->submit($order, $admin);
        $order->refresh();

        $this->assertSame($admin->id, $order->submitted_by);
        $this->assertSame([$this->buyer->id, $admin->id], $order->approvalBlockedUserIds());

        $step = $this->waitingStep($order);
        $this->actingAs($admin)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->assertSame(ApprovalStepStatus::Waiting, $step->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->refresh()->status);
    }

    public function test_the_order_creator_and_submitter_cannot_approve_someone_elses_amendment(): void
    {
        $creator = User::factory()->admin()->create();
        $submitter = User::factory()->admin()->create();
        $order = $this->orders()->createDraft($creator, $this->payload());
        $this->orders()->submit($order, $submitter);
        $order = $this->sendOrder($order);

        $amender = User::factory()->withRole('buyer')->create();
        $payload = $this->amendPayload($order);
        $payload['lines'][0]['qty'] = '20000';
        $this->orders()->amend($order, $amender, $payload, null);
        $order->refresh();

        $this->assertSame([$amender->id, $creator->id, $submitter->id], $order->approvalBlockedUserIds());

        foreach ([$creator, $submitter] as $blocked) {
            try {
                app(ApprovalService::class)->approve($order, $blocked, null, $this->waitingStep($order));
                $this->fail('A blocked user approved the amendment.');
            } catch (AuthorizationException $exception) {
                $this->assertSame(ApprovalService::CREATOR_MESSAGE, $exception->getMessage());
            }

            $this->actingAs($blocked)->post(route('purchasing.approvals.approve', $this->waitingStep($order)))->assertForbidden();
        }

        $this->assertSame(2, $order->refresh()->pending_revision);
        $this->assertSame(1, $order->revision);
    }

    public function test_one_person_cannot_approve_two_steps_of_the_same_order(): void
    {
        $order = $this->submitted();
        $admin = User::factory()->admin()->create();
        $approvals = app(ApprovalService::class);

        $approvals->approve($order->refresh(), $admin, null, $this->waitingStep($order));

        try {
            $approvals->approve($order->refresh(), $admin, null, $this->waitingStep($order));
            $this->fail('The same person approved two steps.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(ApprovalService::SECOND_STEP_MESSAGE, $exception->getMessage());
        }

        $this->assertSame(2, $this->waitingStep($order)->step);
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->refresh()->status);
    }

    public function test_a_viewer_without_prices_view_sees_no_money_on_the_index_show_and_export(): void
    {
        $order = $this->sendOrder($this->submitted());
        $order->lines[0]->forceFill(['qty_received' => '100'])->save();
        $viewer = User::factory()->withRole('viewer')->create();
        $this->assertTrue($viewer->hasPermission('purchasing.orders.view'));
        $this->assertFalse($viewer->hasPermission('purchasing.prices.view'));

        $this->actingAs($viewer)
            ->get(route('purchasing.orders.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canViewPrices', false)
                ->where('orders.data.0.total', null)
                ->where('orders.data.0.received', '0%')
                ->where('kpis.open_count', 1)
                ->where('kpis.open_value', null)
                ->where('kpis.grni_value', null)
                ->where('kpis.grni_count', 1));

        $this->actingAs($viewer)
            ->get(route('purchasing.orders.show', $order))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.view_prices', false)
                ->where('order.lines.0.unit_price', null)
                ->where('order.lines.0.amount', null)
                ->where('order.lines.0.qty', '18,000')
                ->where('order.totals.vatable', null)
                ->where('order.totals.vat', null)
                ->where('order.totals.total', null)
                ->where('order.totals.ewt', null)
                ->where('order.totals.net_payable', null)
                ->where('revisions.0.total', null));

        $csv = $this->actingAs($viewer)->get(route('purchasing.orders.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString($order->number, $csv);
        $this->assertStringStartsWith('PO,Revision,Supplier,Ordered,Expected,"Line types",Currency,Received,Status', $csv);
        $this->assertStringNotContainsString('254800', $csv);
        $this->assertStringNotContainsString('Net payable', $csv);

        // The buyer, who holds purchasing.prices.view, still sees every amount.
        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canViewPrices', true)
                ->where('orders.data.0.total', '254,800.00')
                ->where('kpis.open_value', '254,800.00'));
        $csv = $this->actingAs($this->buyer)->get(route('purchasing.orders.export'))->assertOk()->streamedContent();
        $this->assertStringContainsString('254800.00', $csv);
    }

    public function test_a_pending_amendment_hides_its_totals_and_price_changes_without_prices_view(): void
    {
        $order = $this->sendOrder($this->submitted());
        $payload = $this->amendPayload($order);
        $payload['lines'][1]['unit_price'] = '0.50';
        $this->orders()->amend($order, $this->buyer, $payload, null);

        $this->actingAs(User::factory()->withRole('viewer')->create())
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pendingAmendment.current_total', null)
                ->where('pendingAmendment.new_total', null)
                ->where('pendingAmendment.changes', []));

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.show', $order))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('pendingAmendment.changes', ['Label 320 g price 0.45 → 0.50']));
    }

    public function test_the_inbox_hides_amounts_from_approvers_without_prices_view(): void
    {
        $order = $this->submitted();

        $this->actingAs(User::factory()->withRole('viewer')->create())
            ->get(route('purchasing.approvals.index'))
            ->assertForbidden();

        $approver = $this->userWith(['purchasing.orders.view', 'purchasing.orders.approve', 'users.manage']);

        $this->actingAs($approver)
            ->get(route('purchasing.approvals.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('items', 1)
                ->where('items.0.label', $order->refresh()->approvalLabel())
                ->where('items.0.amount', null)
                ->where('selected.amount', null));

        $this->actingAs(User::factory()->withRole('department_head')->create())
            ->get(route('purchasing.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('items.0.amount', '254800'));
    }

    public function test_an_amendment_keeps_the_vat_basis_the_order_was_priced_under(): void
    {
        $order = $this->sendOrder($this->submitted());
        $payload = $this->amendPayload($order);
        $payload['lines'][0]['qty'] = '20000';
        $revision = $this->orders()->amend($order, $this->buyer, $payload, null);
        $this->assertSame('273840.0000', $revision->snapshot['totals']['total']);

        // Prices switch to VAT-inclusive between the request and its approval: the order keeps its snapshot.
        $settings = PurchasingSetting::current();
        $settings->prices_include_vat = true;
        $settings->save();

        $this->approveAll($order);
        $order->refresh();

        $this->assertSame(2, $order->revision);
        $this->assertFalse($order->prices_include_vat);
        $this->assertSame('273840.0000', $order->total);
        $this->assertSame('244500.0000', $order->vatable_amount);
        $this->assertSame('29340.0000', $order->vat_amount);
        $this->assertSame('170000.0000', $order->lines[0]->amount);
        $this->assertSame('20400.0000', $order->lines[0]->vat_amount);
        $this->assertSame('273840.0000', $revision->refresh()->snapshot['totals']['total']);
    }

    public function test_an_amendment_drops_foreign_currency_when_multi_currency_is_switched_off_before_approval(): void
    {
        $this->setFeature(PurchasingFeature::MultiCurrency, true);
        $order = $this->orders()->createDraft($this->buyer, [...$this->payload(), 'currency' => 'USD', 'fx_rate' => '56.20']);
        $order = $this->sendOrder($this->orders()->submit($order, $this->buyer));
        $this->assertSame('USD', $order->currency);

        $this->orders()->amend($order, $this->buyer, [...$this->amendPayload($order), 'currency' => 'USD', 'fx_rate' => '56.20'], null);
        $this->setFeature(PurchasingFeature::MultiCurrency, false);
        $this->approveAll($order);
        $order->refresh();

        $this->assertSame('PHP', $order->currency);
        $this->assertSame('1.000000', $order->fx_rate);
    }

    public function test_a_new_stock_line_is_refused_at_approval_once_stock_lines_are_off(): void
    {
        $order = $this->sendOrder($this->submitted());
        $payload = $this->amendPayload($order);
        $payload['lines'][] = ['line_type' => 'stock', 'item_id' => $this->label->id, 'qty' => '5', 'uom_id' => $this->label->base_uom_id, 'unit_price' => '1', 'vat_type' => 'vatable'];
        $this->orders()->amend($order, $this->buyer, $payload, null);
        $this->setFeature(PurchasingFeature::StockLines, false);

        try {
            $this->approveAll($order);
            $this->fail('A new stock line was applied while stock lines are off.');
        } catch (DocumentStateException $exception) {
            $this->assertStringContainsString('stock lines are switched off', $exception->getMessage());
        }

        $order->refresh();
        $this->assertSame(1, $order->revision);
        $this->assertSame(2, $order->pending_revision);
        $this->assertCount(5, $order->lines);
    }

    public function test_existing_stock_lines_can_still_be_amended_when_stock_lines_are_off(): void
    {
        $order = $this->sendOrder($this->submitted());
        $this->setFeature(PurchasingFeature::StockLines, false);
        $payload = $this->amendPayload($order);
        $payload['lines'][0]['qty'] = '20000';

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasNoErrors();
        $this->assertSame(2, $order->refresh()->pending_revision);

        $this->approveAll($order);
        $this->assertSame('20000.0000', $order->refresh()->lines[0]->qty_ordered);
        $this->assertSame('stock', $order->lines[0]->line_type->value);

        // A new stock line is still refused.
        $payload = $this->amendPayload($order);
        $payload['lines'][] = ['line_type' => 'stock', 'item_id' => $this->label->id, 'qty' => '5', 'uom_id' => $this->label->base_uom_id, 'unit_price' => '1'];

        $this->actingAs($this->buyer)
            ->post(route('purchasing.orders.amend', $order), $payload)
            ->assertSessionHasErrors('lines.5.line_type');
    }

    public function test_a_foreign_currency_order_is_banded_and_counted_in_pesos(): void
    {
        $this->setFeature(PurchasingFeature::MultiCurrency, true);
        $order = $this->orders()->createDraft($this->buyer, [...$this->payload(), 'currency' => 'USD', 'fx_rate' => '56.20']);
        $this->orders()->submit($order, $this->buyer);
        $order->refresh();

        // USD 254,800 × 56.20 = ₱14,319,760: the over-1M band, not the 254,800 one.
        $this->assertSame('14319760.0000', $order->approvalAmount());
        $roles = ApprovalStep::query()->where('document_id', $order->id)->orderBy('step')->pluck('approver_role_id')->all();
        $this->assertSame([Role::forKey('ops_head')->id, Role::forKey('finance')->id], $roles);

        $this->approveAll($order);

        $this->actingAs($this->buyer)
            ->get(route('purchasing.orders.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('kpis.open_value', '14,319,760.00')
                ->where('orders.data.0.currency', 'USD')
                ->where('orders.data.0.total', '254,800.00'));
    }

    public function test_approved_revisions_cannot_be_changed_or_deleted(): void
    {
        $order = $this->sendOrder($this->submitted());
        $approved = PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->sole();
        $this->assertSame(RevisionStatus::Approved, $approved->status);

        try {
            $approved->change_note = 'Rewritten history';
            $approved->save();
            $this->fail('An approved revision was changed.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        try {
            $approved->refresh()->delete();
            $this->fail('An approved revision was deleted.');
        } catch (LogicException) {
            $this->addToAssertionCount(1);
        }

        $this->assertNull($approved->refresh()->change_note);

        // A revision still waiting for approval can move on.
        $pending = $this->orders()->amend($order, $this->buyer, $this->amendPayload($order), null);
        $pending->change_note = 'Clarified';
        $pending->save();
        $this->assertSame('Clarified', $pending->refresh()->change_note);
    }

    public function test_approval_never_overwrites_an_existing_revision_row(): void
    {
        $order = $this->submitted();
        $existing = new PurchaseOrderRevision(['revision' => 1, 'status' => RevisionStatus::Rejected, 'snapshot' => ['header' => [], 'lines' => [], 'totals' => ['total' => '1']]]);
        $existing->purchase_order_id = $order->id;
        $existing->save();

        try {
            $this->approveAll($order);
            $this->fail('Approval overwrote an existing revision.');
        } catch (DocumentStateException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(RevisionStatus::Rejected, $existing->refresh()->status);
        $this->assertSame('1', $existing->snapshot['totals']['total']);
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->refresh()->status);
    }

    public function test_the_engine_callbacks_refuse_orders_that_are_not_waiting_for_approval(): void
    {
        $draft = $this->orders()->createDraft($this->buyer, $this->payload());
        $approver = User::factory()->admin()->create();

        foreach ([
            fn () => $this->orders()->applyApproval($draft, $approver),
            fn () => $this->orders()->applyRejection($draft, $approver, 'No'),
        ] as $callback) {
            try {
                $callback();
                $this->fail('A draft order was finished by the approval engine.');
            } catch (DocumentStateException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(PurchaseOrderStatus::Draft, $draft->refresh()->status);
        $this->assertSame(0, PurchaseOrderRevision::query()->count());

        // An amendment number whose revision is no longer waiting cannot be applied or rejected.
        $sent = $this->sendOrder($this->submitted());
        $sent->forceFill(['pending_revision' => 1])->save();

        try {
            $this->orders()->applyRejection($sent, $approver, 'No');
            $this->fail('An approved revision was rejected.');
        } catch (DocumentStateException) {
            $this->addToAssertionCount(1);
        }

        $this->assertSame(RevisionStatus::Approved, PurchaseOrderRevision::query()->where('purchase_order_id', $sent->id)->sole()->status);
    }

    public function test_replaying_approve_or_reject_on_a_finished_step_is_refused_without_changes(): void
    {
        $order = $this->submitted();
        $first = $this->waitingStep($order);
        $head = User::factory()->withRole('department_head')->create();
        $ops = User::factory()->withRole('ops_head')->create();

        $this->actingAs($head)->post(route('purchasing.approvals.approve', $first))->assertSessionHasNoErrors();
        $second = $this->waitingStep($order);

        // Approved step: approve and reject again.
        $this->actingAs($ops)->postJson(route('purchasing.approvals.approve', $first))->assertUnprocessable();
        $this->actingAs($ops)->postJson(route('purchasing.approvals.reject', $first), ['comment' => 'Replay'])->assertUnprocessable();
        $this->assertSame(ApprovalStepStatus::Approved, $first->refresh()->status);
        $this->assertSame($head->id, $first->approver_id);
        $this->assertSame(ApprovalStepStatus::Waiting, $second->refresh()->status);

        // Rejected at step 2: step 2 is rejected, nothing left waiting.
        $this->actingAs($ops)->post(route('purchasing.approvals.reject', $second), ['comment' => 'Split it'])->assertSessionHasNoErrors();
        $this->assertSame(PurchaseOrderStatus::Draft, $order->refresh()->status);
        $this->actingAs($ops)->postJson(route('purchasing.approvals.approve', $second))->assertUnprocessable();

        // Resubmitted: the steps of the old round are stale.
        $this->orders()->submit($order, $this->buyer);
        $fresh = $this->waitingStep($order);
        $this->assertNotSame($first->id, $fresh->id);

        $this->actingAs(User::factory()->withRole('department_head')->create())->postJson(route('purchasing.approvals.approve', $first))->assertUnprocessable();
        $this->actingAs($ops)->postJson(route('purchasing.approvals.reject', $second), ['comment' => 'Stale'])->assertUnprocessable();

        $this->assertSame(ApprovalStepStatus::Waiting, $fresh->refresh()->status);
        $this->assertSame(ApprovalStepStatus::Rejected, $second->refresh()->status);
        $this->assertSame('Split it', $second->comment);
        $this->assertSame(PurchaseOrderStatus::ForApproval, $order->refresh()->status);

        // A skipped step (cancelled order) cannot be acted on either.
        $other = $this->submitted();
        $pending = ApprovalStep::query()->where('document_id', $other->id)->where('step', 2)->sole();
        $this->orders()->cancel($other, $this->buyer, 'Not needed');
        $this->assertSame(ApprovalStepStatus::Skipped, $pending->refresh()->status);
        $this->actingAs($ops)->postJson(route('purchasing.approvals.approve', $pending))->assertUnprocessable();
        $this->assertSame(ApprovalStepStatus::Skipped, $pending->refresh()->status);
        $this->assertSame(PurchaseOrderStatus::Cancelled, $other->refresh()->status);
    }

    private function orders(): PurchaseOrderService
    {
        return app(PurchaseOrderService::class);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        return [
            'supplier_id' => $this->supplier->id,
            'order_date' => now()->toDateString(),
            'expected_date' => now()->addWeek()->toDateString(),
            'lines' => [
                ['line_type' => 'stock', 'item_id' => $this->bottle->id, 'qty' => '18000', 'uom_id' => $this->bottle->base_uom_id, 'unit_price' => '8.50', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'stock', 'item_id' => $this->label->id, 'qty' => '20000', 'uom_id' => $this->label->base_uom_id, 'unit_price' => '0.45', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'non_stock', 'description' => 'Shrink film roll', 'expense_account' => '6150', 'qty' => '10', 'uom_label' => 'rolls', 'unit_price' => '1250', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
                ['line_type' => 'service', 'description' => 'Label artwork revision', 'expense_account' => '6420', 'qty' => '1', 'uom_label' => 'job', 'unit_price' => '8000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC160'],
                ['line_type' => 'asset', 'description' => 'Handheld label applicator', 'asset_class' => 'Equipment', 'qty' => '1', 'uom_label' => 'unit', 'unit_price' => '45000', 'vat_type' => 'vatable', 'ewt_atc' => 'WC158'],
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function amendPayload(PurchaseOrder $order): array
    {
        $payload = $this->payload();

        foreach ($order->lines()->get() as $position => $line) {
            $payload['lines'][$position]['id'] = $line->id;
        }

        return $payload;
    }

    private function submitted(): PurchaseOrder
    {
        return $this->orders()->submit($this->orders()->createDraft($this->buyer, $this->payload()), $this->buyer);
    }

    private function sendOrder(PurchaseOrder $order): PurchaseOrder
    {
        $this->approveAll($order);

        return $this->orders()->send($order->refresh(), $this->buyer)->refresh();
    }

    private function waitingStep(PurchaseOrder $order): ApprovalStep
    {
        return ApprovalStep::query()->where('document_id', $order->id)->where('status', ApprovalStepStatus::Waiting)->orderBy('id')->firstOrFail();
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

    /** @param list<string> $keys */
    private function userWith(array $keys): User
    {
        $role = Role::query()->create(['key' => 'custom_approver', 'name' => 'Custom approver', 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->whereIn('key', $keys)->pluck('id')->all());

        return User::factory()->create(['role_id' => $role->id]);
    }

    private function setFeature(PurchasingFeature $feature, bool $on): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), $feature->value => $on];
        $settings->save();
    }
}
