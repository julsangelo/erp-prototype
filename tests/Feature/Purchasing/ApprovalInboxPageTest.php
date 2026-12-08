<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Models\ApprovalStep;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\UsesFakeApprovalDocuments;
use Tests\TestCase;

class ApprovalInboxPageTest extends TestCase
{
    use LazilyRefreshDatabase, UsesFakeApprovalDocuments;

    public function test_with_nothing_waiting_the_inbox_is_empty(): void
    {
        $this->withoutVite();

        $this->actingAs(User::factory()->withRole('department_head')->create())
            ->get(route('purchasing.approvals.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/approvals/index')
                ->where('tabs', [
                    ['value' => 'all', 'label' => 'All', 'count' => 0],
                    ['value' => 'purchase_request', 'label' => 'Purchase requests', 'count' => 0],
                    ['value' => 'purchase_order', 'label' => 'Purchase orders', 'count' => 0],
                    ['value' => 'vendor_return', 'label' => 'Returns', 'count' => 0],
                    ['value' => 'over_receipt', 'label' => 'Over-receipts', 'count' => 0],
                ])
                ->where('items', [])
                ->where('selected', null));
    }

    public function test_the_inbox_shows_tabs_items_and_the_selected_document(): void
    {
        $this->withoutVite();
        $this->registerFakeApprovalDocuments();
        $buyer = User::factory()->withRole('buyer')->create(['name' => 'J. Reyes']);
        $order = $this->fakeDocument('250000', $buyer);
        $request = $this->fakeDocument('1200', $buyer, ['document_type' => 'purchase_request']);
        app(ApprovalService::class)->start($order);
        app(ApprovalService::class)->start($request);
        $head = User::factory()->withRole('department_head')->create();

        $this->actingAs($head)
            ->get(route('purchasing.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.type', 'all')
                ->where('tabs', [
                    ['value' => 'all', 'label' => 'All', 'count' => 2],
                    ['value' => 'purchase_request', 'label' => 'Purchase requests', 'count' => 1],
                    ['value' => 'purchase_order', 'label' => 'Purchase orders', 'count' => 1],
                    ['value' => 'vendor_return', 'label' => 'Returns', 'count' => 0],
                    ['value' => 'over_receipt', 'label' => 'Over-receipts', 'count' => 0],
                ])
                ->has('items', 2)
                ->where('items.0.label', $order->approvalLabel())
                ->where('items.0.amount', '250000')
                ->where('items.0.step', 1)
                ->where('items.0.steps_total', 2)
                ->where('items.0.requested_by', 'J. Reyes')
                ->where('items.0.approver_role', 'Department head')
                ->where('selected.step_id', ApprovalStep::query()->where('document_id', $order->id)->where('step', 1)->value('id'))
                ->has('selected.steps', 2)
                ->where('selected.steps.0.status', 'waiting')
                ->where('selected.steps.1.role_name', 'Operations head'));

        $this->get(route('purchasing.approvals.index', ['type' => 'purchase_request']))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.type', 'purchase_request')
                ->has('items', 1)
                ->where('items.0.document_type', 'purchase_request'));
    }

    public function test_approving_and_rejecting_through_the_routes(): void
    {
        $this->registerFakeApprovalDocuments();
        $order = $this->fakeDocument('1000');
        [$step] = app(ApprovalService::class)->start($order);
        $head = User::factory()->withRole('department_head')->create();

        $this->actingAs($head)
            ->post(route('purchasing.approvals.approve', $step), ['comment' => 'OK'])
            ->assertSessionHasNoErrors()
            ->assertRedirectToRoute('purchasing.approvals.index')
            ->assertInertiaFlash('message', "Approved {$order->approvalLabel()}.");
        $this->assertSame('approved', $order->fresh()?->status);

        $this->post(route('purchasing.approvals.approve', $step))->assertSessionHasErrors(['approval' => 'This step is no longer waiting for approval.']);

        $other = $this->fakeDocument('1000');
        [$otherStep] = app(ApprovalService::class)->start($other);

        $this->post(route('purchasing.approvals.reject', $otherStep), ['comment' => ''])->assertSessionHasErrors(['comment' => 'Give a reason for rejecting.']);
        $this->post(route('purchasing.approvals.reject', $otherStep), ['comment' => 'Duplicate order'])->assertSessionHasNoErrors();
        $this->assertSame(ApprovalStepStatus::Rejected, $otherStep->fresh()?->status);
        $this->assertSame('rejected', $other->fresh()?->status);
    }

    public function test_the_creator_and_wrong_roles_get_403_from_the_routes(): void
    {
        $this->registerFakeApprovalDocuments();
        $head = User::factory()->withRole('department_head')->create();
        $own = $this->fakeDocument('1000', $head);
        [$step] = app(ApprovalService::class)->start($own);

        $this->actingAs($head)->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->actingAs(User::factory()->withRole('finance')->create())->post(route('purchasing.approvals.approve', $step))->assertForbidden();
        $this->actingAs(User::factory()->withRole('warehouse_clerk')->create())->get(route('purchasing.approvals.index'))->assertForbidden();

        $this->assertSame(ApprovalStepStatus::Waiting, $step->fresh()?->status);
    }

    public function test_steps_of_unregistered_types_return_404(): void
    {
        $this->registerFakeApprovalDocuments([]);
        $document = $this->fakeDocument('1000');
        [$step] = app(ApprovalService::class)->start($document);

        $this->actingAs(User::factory()->admin()->create())->post(route('purchasing.approvals.approve', $step))->assertNotFound();
    }

    public function test_a_role_with_only_requests_approve_opens_the_inbox_and_sees_request_steps_only(): void
    {
        $this->withoutVite();
        $this->registerFakeApprovalDocuments();
        $buyer = User::factory()->withRole('buyer')->create();
        $order = $this->fakeDocument('250000', $buyer);
        $request = $this->fakeDocument('1200', $buyer, ['document_type' => 'purchase_request']);
        app(ApprovalService::class)->start($order);
        app(ApprovalService::class)->start($request);
        ApprovalStep::query()->update(['approver_role_id' => null]);

        $role = Role::create(['key' => 'request_approver', 'name' => 'Request approver', 'is_system' => false]);
        $role->permissions()->attach(Permission::query()->where('key', 'purchasing.requests.approve')->pluck('id')->all());
        $approver = User::factory()->create(['role_id' => $role->id]);

        $this->actingAs($approver)
            ->get(route('purchasing.approvals.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tabs.0.count', 1)
                ->has('items', 1)
                ->where('items.0.label', $request->approvalLabel()));
    }
}
