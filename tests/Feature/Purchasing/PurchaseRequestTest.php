<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Exceptions\DocumentStateException;
use App\Models\ActivityLog;
use App\Models\ApprovalStep;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\PurchaseRequest;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseRequestSource;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\PurchaseRequestService;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use InvalidArgumentException;
use Tests\TestCase;

class PurchaseRequestTest extends TestCase
{
    use LazilyRefreshDatabase;

    private Item $item;

    protected function setUp(): void
    {
        parent::setUp();

        $this->item = Item::factory()->create(['is_purchasable' => true]);
    }

    public function test_a_requester_saves_a_draft_with_a_number_and_lines(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();

        $response = $this->actingAs($clerk)->post(route('purchasing.requests.store'), $this->payload());

        $request = PurchaseRequest::query()->sole();
        $response->assertSessionHasNoErrors()->assertRedirectToRoute('purchasing.requests.show', $request);
        $this->assertSame('PR-'.now()->format('Y').'-0001', $request->number);
        $this->assertSame(PurchaseRequestStatus::Draft, $request->status);
        $this->assertSame(PurchaseRequestSource::Manual, $request->source);
        $this->assertSame($clerk->id, $request->created_by);
        $this->assertSame($clerk->id, $request->requested_by);
        $line = $request->lines()->sole();
        $this->assertSame('500.0000', $line->qty);
        $this->assertSame('68.500000', $line->est_unit_cost);
        $this->assertSame(1, $line->line_no);
        $this->assertSame(1, ActivityLog::query()->where('event', 'purchase_request.created')->count());

        $this->post(route('purchasing.requests.store'), $this->payload())->assertSessionHasNoErrors();
        $this->assertSame('PR-'.now()->format('Y').'-0002', PurchaseRequest::query()->latest('id')->firstOrFail()->number);
    }

    public function test_lines_are_validated_against_the_item_and_its_units(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->actingAs($clerk);
        $notBuyable = Item::factory()->create(['is_purchasable' => false]);
        $otherUnit = Uom::factory()->create();

        $this->post(route('purchasing.requests.store'), $this->payload(['lines' => []]))->assertSessionHasErrors('lines');
        $this->post(route('purchasing.requests.store'), $this->payload(['lines' => [['item_id' => $notBuyable->id, 'qty' => '1', 'uom_id' => $notBuyable->base_uom_id]]]))
            ->assertSessionHasErrors('lines.0.item_id');
        $this->post(route('purchasing.requests.store'), $this->payload(['lines' => [['item_id' => $this->item->id, 'qty' => '1', 'uom_id' => $otherUnit->id]]]))
            ->assertSessionHasErrors('lines.0.uom_id');
        $this->post(route('purchasing.requests.store'), $this->payload(['lines' => [['item_id' => $this->item->id, 'qty' => '0', 'uom_id' => $this->item->base_uom_id]]]))
            ->assertSessionHasErrors('lines.0.qty');
        $this->assertSame(0, PurchaseRequest::query()->count());

        ItemUomConversion::query()->create([
            'company_id' => $this->item->company_id, 'item_id' => $this->item->id, 'uom_id' => $otherUnit->id,
            'factor_to_base' => '12', 'is_purchase' => true, 'is_sales' => false,
        ]);
        $this->post(route('purchasing.requests.store'), $this->payload(['lines' => [['item_id' => $this->item->id, 'qty' => '1', 'uom_id' => $otherUnit->id]]]))
            ->assertSessionHasNoErrors();
    }

    public function test_a_draft_is_edited_and_other_statuses_are_not(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->draft($clerk);
        $lineId = $request->lines()->sole()->id;
        $second = Item::factory()->create(['is_purchasable' => true]);

        $this->actingAs($clerk)->put(route('purchasing.requests.update', $request), $this->payload([
            'notes' => 'Urgent',
            'lines' => [
                ['id' => $lineId, 'item_id' => $this->item->id, 'qty' => '20', 'uom_id' => $this->item->base_uom_id],
                ['item_id' => $second->id, 'qty' => '3', 'uom_id' => $second->base_uom_id],
            ],
        ]))->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame('Urgent', $request->notes);
        $this->assertCount(2, $request->lines);
        $this->assertSame($lineId, $request->lines->first()?->id);
        $this->assertSame('20.0000', $request->lines->first()->qty);

        $this->put(route('purchasing.requests.update', $request), $this->payload([
            'lines' => [['id' => $lineId, 'item_id' => $this->item->id, 'qty' => '1', 'uom_id' => $this->item->base_uom_id]],
        ]));
        $this->assertCount(1, $request->refresh()->lines, 'missing lines are removed from a draft');

        $this->post(route('purchasing.requests.submit', $request))->assertSessionHasNoErrors();
        $this->put(route('purchasing.requests.update', $request), $this->payload())->assertSessionHasErrors('document');
    }

    public function test_submitting_starts_the_approval_on_the_estimated_value(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->draft($clerk, [['item_id' => $this->item->id, 'qty' => '1000', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => '68.5']]);

        $this->actingAs($clerk)->post(route('purchasing.requests.submit', $request))
            ->assertRedirectToRoute('purchasing.requests.show', $request);

        $request->refresh();
        $this->assertSame(PurchaseRequestStatus::ForApproval, $request->status);
        $this->assertSame('68500.0000', $request->approvalAmount());
        // 68,500 is in the 50,000.01 - 1,000,000 band: department head, then operations head.
        $steps = ApprovalStep::query()->where('document_type', ApprovalDocumentType::PurchaseRequest)->where('document_id', $request->id)->orderBy('step')->get();
        $this->assertCount(2, $steps);
        $this->assertSame(ApprovalStepStatus::Waiting, $steps[0]->status);
        $this->assertSame(ApprovalStepStatus::Pending, $steps[1]->status);

        $this->post(route('purchasing.requests.submit', $request))->assertSessionHasErrors('document');
    }

    public function test_an_empty_draft_cannot_be_submitted(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->draft($clerk);
        $request->lines()->delete();

        $this->actingAs($clerk)->post(route('purchasing.requests.submit', $request))->assertSessionHasErrors('document');
        $this->assertSame(PurchaseRequestStatus::Draft, $request->refresh()->status);
    }

    public function test_the_approval_inbox_approves_a_request_end_to_end(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->submitted($clerk, '10');

        $head = User::factory()->withRole('department_head')->create();
        $step = ApprovalStep::query()->where('document_id', $request->id)->sole();

        $this->actingAs($head)->post(route('purchasing.approvals.approve', $step), ['comment' => 'OK'])
            ->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame(PurchaseRequestStatus::Approved, $request->status);
        $this->assertSame($head->id, $request->approved_by);
        $this->assertNotNull($request->approved_at);
        $this->assertSame(1, ActivityLog::query()->where('event', 'purchase_request.approved')->count());
    }

    public function test_the_creator_can_never_approve_their_own_request(): void
    {
        $admin = User::factory()->admin()->create();
        $request = $this->submitted($admin, '10');
        $step = ApprovalStep::query()->where('document_id', $request->id)->sole();

        $this->actingAs($admin)->post(route('purchasing.approvals.approve', $step))->assertForbidden();

        $this->assertSame(PurchaseRequestStatus::ForApproval, $request->refresh()->status);
        $this->assertSame(ApprovalStepStatus::Waiting, $step->refresh()->status);
    }

    public function test_an_admin_who_submits_someone_elses_request_cannot_approve_it(): void
    {
        $buyer = User::factory()->withRole('buyer')->create();
        $admin = User::factory()->admin()->create();
        $request = app(PurchaseRequestService::class)->submit($this->draft($buyer), $admin)->refresh();
        $step = ApprovalStep::query()->where('document_id', $request->id)->sole();

        $this->assertSame($admin->id, $request->submitted_by);
        $this->assertSame([$buyer->id, $admin->id], $request->approvalBlockedUserIds());
        $this->actingAs($admin)->post(route('purchasing.approvals.approve', $step))->assertForbidden();

        $this->assertSame(PurchaseRequestStatus::ForApproval, $request->refresh()->status);
        $this->assertSame(ApprovalStepStatus::Waiting, $step->refresh()->status);
    }

    public function test_the_engine_callbacks_refuse_requests_that_are_not_waiting_for_approval(): void
    {
        $approver = User::factory()->admin()->create();
        $service = app(PurchaseRequestService::class);
        $draft = $this->draft(User::factory()->withRole('buyer')->create());

        foreach ([
            fn () => $service->markApproved($draft, $approver),
            fn () => $service->markRejected($draft, $approver, 'No'),
        ] as $callback) {
            try {
                $callback();
                $this->fail('A draft request was finished by the approval engine.');
            } catch (DocumentStateException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertSame(PurchaseRequestStatus::Draft, $draft->refresh()->status);
        $this->assertNull($draft->approved_by);
    }

    public function test_a_rejected_request_returns_to_draft_with_the_reason(): void
    {
        $this->withoutVite();
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->submitted($clerk, '10');
        $step = ApprovalStep::query()->where('document_id', $request->id)->sole();

        $this->actingAs(User::factory()->withRole('department_head')->create())
            ->post(route('purchasing.approvals.reject', $step), ['comment' => 'Use the blanket order.'])
            ->assertSessionHasNoErrors();

        $request->refresh();
        $this->assertSame(PurchaseRequestStatus::Draft, $request->status);
        $this->assertSame('Use the blanket order.', $request->rejection_comment);

        $this->actingAs($clerk)->get(route('purchasing.requests.show', $request))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('request.rejection_comment', 'Use the blanket order.')
                ->where('can.update', true));

        $this->post(route('purchasing.requests.submit', $request))->assertSessionHasNoErrors();
        $this->assertSame(PurchaseRequestStatus::ForApproval, $request->refresh()->status);
        $this->assertNull($request->rejection_comment);
    }

    public function test_cancelling_skips_open_approval_steps(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->submitted($clerk, '10');

        $this->actingAs($clerk)->post(route('purchasing.requests.cancel', $request))->assertSessionHasNoErrors();

        $this->assertSame(PurchaseRequestStatus::Cancelled, $request->refresh()->status);
        $this->assertSame(ApprovalStepStatus::Skipped, ApprovalStep::query()->where('document_id', $request->id)->sole()->status);
        $this->post(route('purchasing.requests.cancel', $request))->assertSessionHasErrors('document');
    }

    public function test_the_index_filters_by_status_and_sums_estimates(): void
    {
        $this->withoutVite();
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $this->draft($clerk, [['item_id' => $this->item->id, 'qty' => '2', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => '10.25']]);
        $this->submitted($clerk, '5');

        $this->actingAs(User::factory()->withRole('buyer')->create())->get(route('purchasing.requests.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('purchasing/requests/index')
                ->where('statusCounts.all', 2)
                ->where('statusCounts.draft', 1)
                ->where('statusCounts.for_approval', 1)
                ->has('requests.data', 2)
                ->where('requests.data.1.est_value', '20.5'));

        $this->get(route('purchasing.requests.index', ['status' => 'for_approval']))
            ->assertInertia(fn (AssertableInertia $page) => $page->has('requests.data', 1)->where('filters.status', 'for_approval'));
    }

    public function test_an_approved_request_offers_a_purchase_order_only_to_order_creators(): void
    {
        $this->withoutVite();
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->submitted($clerk, '10');
        $head = User::factory()->withRole('department_head')->create();
        app(ApprovalService::class)->approve($request, $head);

        $this->actingAs(User::factory()->withRole('buyer')->create())->get(route('purchasing.requests.show', $request))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create_po', true)->where('can.update', false)->where('request.status', 'approved'));
        $this->actingAs($head)->get(route('purchasing.requests.show', $request))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('can.create_po', false));
    }

    public function test_inventory_can_raise_a_draft_from_suggestions(): void
    {
        $second = Item::factory()->create(['is_purchasable' => true]);

        $request = app(PurchaseRequestService::class)->createFromSuggestions([
            ['item_id' => $this->item->id, 'qty' => '500', 'uom_id' => $this->item->base_uom_id, 'needed_by' => '2026-12-20', 'est_unit_cost' => '68.5', 'source_type' => 'mrp_run', 'source_id' => 42],
            ['item_id' => $second->id, 'qty' => 8, 'uom_id' => $second->base_uom_id],
        ], 'planning');

        $this->assertSame(PurchaseRequestStatus::Draft, $request->status);
        $this->assertSame(PurchaseRequestSource::Planning, $request->source);
        $this->assertNull($request->created_by);
        $this->assertStringStartsWith('PR-'.now()->format('Y').'-', $request->number);
        $this->assertCount(2, $request->lines);
        $first = $request->lines[0];
        $this->assertSame('mrp_run', $first->source_type);
        $this->assertSame(42, $first->source_id);
        $this->assertSame('2026-12-20', $first->needed_by?->toDateString());
        $this->assertSame('68.500000', $first->est_unit_cost);
        $this->assertNull($request->lines[1]->est_unit_cost);
        $this->assertSame(2, $request->lines[1]->line_no);

        // A person who submits a system-raised draft becomes its creator, so they cannot approve it.
        $submitter = User::factory()->withRole('buyer')->create();
        app(PurchaseRequestService::class)->submit($request, $submitter);
        $this->assertSame([$submitter->id], $request->refresh()->approvalBlockedUserIds());
    }

    public function test_suggestions_reject_unknown_sources_empty_input_and_bad_lines(): void
    {
        $service = app(PurchaseRequestService::class);
        $line = ['item_id' => $this->item->id, 'qty' => '1', 'uom_id' => $this->item->base_uom_id];

        try {
            $service->createFromSuggestions([$line], 'whim');
            $this->fail('Unknown source accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            $service->createFromSuggestions([], 'manual');
            $this->fail('Empty suggestions accepted.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(ValidationException::class);

        try {
            $service->createFromSuggestions([$line, ['item_id' => $this->item->id, 'qty' => '0', 'uom_id' => $this->item->base_uom_id]], 'replenishment');
        } finally {
            $this->assertSame(0, PurchaseRequest::query()->count(), 'nothing is saved when one line is bad');
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public function test_estimated_costs_are_null_without_prices_view(): void
    {
        $this->withoutVite();
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->draft($clerk);

        $this->actingAs($clerk)->get(route('purchasing.requests.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canViewPrices', false)
                ->where('requests.data.0.est_value', null));

        $this->get(route('purchasing.requests.show', $request))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('can.view_prices', false)
                ->where('request.est_total', null)
                ->where('request.lines.0.est_unit_cost', null)
                ->where('request.lines.0.amount', null));

        $this->actingAs(User::factory()->withRole('buyer')->create())->get(route('purchasing.requests.show', $request))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('request.est_total', '50')
                ->where('request.lines.0.est_unit_cost', '10'));
    }

    public function test_an_update_without_prices_view_keeps_the_stored_estimates(): void
    {
        $clerk = User::factory()->withRole('warehouse_clerk')->create();
        $request = $this->draft($clerk);
        $lineId = $request->lines()->sole()->id;

        $this->actingAs($clerk)->put(route('purchasing.requests.update', $request), $this->payload([
            'lines' => [['id' => $lineId, 'item_id' => $this->item->id, 'qty' => '7', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => null]],
        ]))->assertSessionHasNoErrors();
        $this->put(route('purchasing.requests.update', $request), $this->payload([
            'lines' => [['id' => $lineId, 'item_id' => $this->item->id, 'qty' => '8', 'uom_id' => $this->item->base_uom_id]],
        ]))->assertSessionHasNoErrors();

        $line = $request->lines()->sole();
        $this->assertSame('8.0000', $line->qty);
        $this->assertSame('10.000000', $line->est_unit_cost);

        $this->put(route('purchasing.requests.update', $request), $this->payload([
            'lines' => [['id' => $lineId, 'item_id' => $this->item->id, 'qty' => '8', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => '12']],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('12.000000', $line->refresh()->est_unit_cost);

        $this->actingAs(User::factory()->withRole('buyer')->create())->put(route('purchasing.requests.update', $request), $this->payload([
            'lines' => [['id' => $lineId, 'item_id' => $this->item->id, 'qty' => '8', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => null]],
        ]))->assertSessionHasNoErrors();
        $this->assertNull($line->refresh()->est_unit_cost);
    }

    private function payload(array $overrides = []): array
    {
        return [
            'needed_by' => '2026-12-20',
            'lines' => [['item_id' => $this->item->id, 'qty' => '500', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => '68.5']],
            ...$overrides,
        ];
    }

    /** @param  list<array<string, mixed>>|null  $lines */
    private function draft(User $creator, ?array $lines = null): PurchaseRequest
    {
        return app(PurchaseRequestService::class)->createDraft(
            [],
            $lines ?? [['item_id' => $this->item->id, 'qty' => '5', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => '10']],
            $creator,
        );
    }

    private function submitted(User $creator, string $unitCost): PurchaseRequest
    {
        $request = $this->draft($creator, [['item_id' => $this->item->id, 'qty' => '5', 'uom_id' => $this->item->base_uom_id, 'est_unit_cost' => $unitCost]]);

        return app(PurchaseRequestService::class)->submit($request, $creator);
    }
}
