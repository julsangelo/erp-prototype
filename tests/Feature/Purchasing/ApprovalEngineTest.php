<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalInbox;
use App\Approvals\ApprovalRegistry;
use App\Approvals\ApprovalService;
use App\Models\ActivityLog;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Department;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchasingFeature;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Support\FakeApprovalDocument;
use Tests\Support\UsesFakeApprovalDocuments;
use Tests\TestCase;

class ApprovalEngineTest extends TestCase
{
    use LazilyRefreshDatabase, UsesFakeApprovalDocuments;

    private ApprovalService $approvals;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFakeApprovalDocuments();
        $this->approvals = app(ApprovalService::class);
    }

    public function test_the_default_matrix_is_installed_for_requests_and_orders(): void
    {
        foreach (ApprovalDocumentType::matrixTypes() as $type) {
            $this->assertSame(5, ApprovalRule::query()->where('document_type', $type)->where('status', 'active')->count());
        }

        $this->assertSame(0, ApprovalRule::query()->where('document_type', ApprovalDocumentType::VendorReturn)->count());
    }

    public function test_the_amount_band_picks_the_approvers(): void
    {
        $head = Role::forKey('department_head')->id;
        $ops = Role::forKey('ops_head')->id;
        $finance = Role::forKey('finance')->id;

        $this->assertSame([$head], $this->approvals->approverRoleIds($this->fakeDocument('0')));
        $this->assertSame([$head], $this->approvals->approverRoleIds($this->fakeDocument('50000.00')));
        $this->assertSame([$head, $ops], $this->approvals->approverRoleIds($this->fakeDocument('50000.01')));
        $this->assertSame([$head, $ops], $this->approvals->approverRoleIds($this->fakeDocument('1000000')));
        $this->assertSame([$ops, $finance], $this->approvals->approverRoleIds($this->fakeDocument('1000000.01')));
        $this->assertSame([$ops, $finance], $this->approvals->approverRoleIds($this->fakeDocument('987654321.99')));
    }

    public function test_starting_creates_a_waiting_first_step_and_pending_later_steps(): void
    {
        $document = $this->fakeDocument('250000');

        $steps = $this->approvals->start($document);

        $this->assertCount(2, $steps);
        $this->assertSame([1, 2], array_map(fn (ApprovalStep $step): int => $step->step, $steps));
        $this->assertSame(ApprovalStepStatus::Waiting, $steps[0]->status);
        $this->assertSame(ApprovalStepStatus::Pending, $steps[1]->status);
        $this->assertSame(Role::forKey('department_head')->id, $steps[0]->approver_role_id);
        $this->assertSame(Role::forKey('ops_head')->id, $steps[1]->approver_role_id);
        $this->assertSame(1, $steps[0]->revision);

        $log = ActivityLog::query()->where('event', 'approval.started')->sole();
        $this->assertSame('purchase_order', $log->properties['document_type'] ?? null);
        $this->assertSame(2, $log->properties['steps'] ?? null);

        $this->expectException(ValidationException::class);
        $this->approvals->start($document);
    }

    public function test_a_department_rule_beats_the_any_department_rule(): void
    {
        $production = Department::factory()->create(['code' => 'PROD']);
        $warehouse = Department::factory()->create(['code' => 'WH']);
        ApprovalRule::factory()->create([
            'department_id' => $production->id,
            'min_amount' => '0',
            'max_amount' => '100000',
            'step' => 1,
            'approver_role_id' => Role::forKey('finance')->id,
        ]);

        $this->assertSame([Role::forKey('finance')->id], $this->approvals->approverRoleIds($this->fakeDocument('20000', attributes: ['department_id' => $production->id])));
        $this->assertSame([Role::forKey('department_head')->id], $this->approvals->approverRoleIds($this->fakeDocument('20000', attributes: ['department_id' => $warehouse->id])));
        $this->assertSame([Role::forKey('department_head')->id], $this->approvals->approverRoleIds($this->fakeDocument('20000')));
        // Outside the department band the any-department rule applies again.
        $this->assertSame([Role::forKey('ops_head')->id, Role::forKey('finance')->id], $this->approvals->approverRoleIds($this->fakeDocument('2000000', attributes: ['department_id' => $production->id])));
    }

    public function test_rules_of_another_type_or_archived_rules_are_ignored(): void
    {
        ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseRequest)->update(['status' => 'archived']);

        $request = $this->fakeDocument('100', attributes: ['document_type' => 'purchase_request']);

        $this->assertSame([null], $this->approvals->approverRoleIds($request));
        $this->assertSame([Role::forKey('department_head')->id], $this->approvals->approverRoleIds($this->fakeDocument('100')));
    }

    public function test_two_steps_are_approved_in_order_and_the_document_is_told(): void
    {
        $document = $this->fakeDocument('250000');
        $this->approvals->start($document);
        $head = User::factory()->withRole('department_head')->create();
        $ops = User::factory()->withRole('ops_head')->create();

        $this->assertFalse($this->approvals->canAct($ops, $this->stepOf($document, 2), $document));
        $this->assertTrue($this->approvals->canAct($head, $this->stepOf($document, 1), $document));

        $this->approvals->approve($document, $head, 'Within budget');

        $this->assertSame(ApprovalStepStatus::Approved, $this->stepOf($document, 1)->status);
        $this->assertSame($head->id, $this->stepOf($document, 1)->approver_id);
        $this->assertSame('Within budget', $this->stepOf($document, 1)->comment);
        $this->assertNotNull($this->stepOf($document, 1)->acted_at);
        $this->assertSame(ApprovalStepStatus::Waiting, $this->stepOf($document, 2)->status);
        $this->assertSame('for_approval', $document->fresh()?->status);

        $this->approvals->approve($document, $ops);

        $this->assertSame(ApprovalStepStatus::Approved, $this->stepOf($document, 2)->status);
        $this->assertSame('approved', $document->fresh()?->status);
        $this->assertSame($ops->id, $document->fresh()?->approved_by);
        $this->assertSame(2, ActivityLog::query()->where('event', 'approval.approved')->count());

        $this->expectException(ValidationException::class);
        $this->approvals->approve($document, $ops);
    }

    public function test_the_creator_cannot_approve_their_own_document(): void
    {
        $creator = User::factory()->withRole('department_head')->create();
        $document = $this->fakeDocument('1000', $creator);
        $this->approvals->start($document);

        $this->assertFalse($this->approvals->canAct($creator, $this->stepOf($document, 1), $document));

        try {
            $this->approvals->approve($document, $creator);
            $this->fail('The creator approved their own document.');
        } catch (AuthorizationException $exception) {
            $this->assertSame('The person who created this document cannot approve it.', $exception->getMessage());
        }

        $admin = User::factory()->admin()->create();
        $ownByAdmin = $this->fakeDocument('1000', $admin);
        $this->approvals->start($ownByAdmin);
        $this->assertFalse($this->approvals->canAct($admin, $this->stepOf($ownByAdmin, 1), $ownByAdmin));
        $this->assertSame(ApprovalStepStatus::Waiting, $this->stepOf($document, 1)->status);
    }

    public function test_the_same_person_cannot_approve_two_steps_of_one_revision(): void
    {
        $document = $this->fakeDocument('250000');
        $this->approvals->start($document);
        $admin = User::factory()->admin()->create();

        $this->approvals->approve($document, $admin);

        try {
            $this->approvals->approve($document, $admin);
            $this->fail('One person approved both steps.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(ApprovalService::SECOND_STEP_MESSAGE, $exception->getMessage());
        }

        $this->assertSame(ApprovalStepStatus::Waiting, $this->stepOf($document, 2)->status);
        $this->approvals->approve($document, User::factory()->withRole('ops_head')->create());
        $this->assertSame('approved', $document->fresh()?->status);
    }

    public function test_a_user_without_the_step_role_is_refused(): void
    {
        $document = $this->fakeDocument('1000');
        $this->approvals->start($document);
        $finance = User::factory()->withRole('finance')->create();

        $this->assertFalse($this->approvals->canAct($finance, $this->stepOf($document, 1), $document));
        $this->expectExceptionObject(new AuthorizationException('This step must be approved by a Department head.'));

        $this->approvals->approve($document, $finance);
    }

    public function test_a_user_without_the_approve_permission_is_refused_even_with_the_role(): void
    {
        $document = $this->fakeDocument('1000', attributes: ['document_type' => 'purchase_request']);
        $this->approvals->start($document);
        // Finance approves orders but not requests.
        ApprovalStep::query()->update(['approver_role_id' => Role::forKey('finance')->id]);
        $finance = User::factory()->withRole('finance')->create();

        $this->expectExceptionObject(new AuthorizationException('You do not have permission to approve this document.'));

        $this->approvals->approve($document, $finance);
    }

    public function test_rejecting_skips_the_remaining_steps(): void
    {
        $document = $this->fakeDocument('2500000');
        $this->approvals->start($document);
        $ops = User::factory()->withRole('ops_head')->create();

        try {
            $this->approvals->reject($document, $ops, '   ');
            $this->fail('Rejected without a reason.');
        } catch (ValidationException $exception) {
            $this->assertSame(['comment' => ['Give a reason for rejecting.']], $exception->errors());
        }

        $this->approvals->reject($document, $ops, 'Get a second quote first.');

        $this->assertSame(ApprovalStepStatus::Rejected, $this->stepOf($document, 1)->status);
        $this->assertSame('Get a second quote first.', $this->stepOf($document, 1)->comment);
        $this->assertSame(ApprovalStepStatus::Skipped, $this->stepOf($document, 2)->status);
        $this->assertSame('rejected', $document->fresh()?->status);
        $this->assertSame('Get a second quote first.', $document->fresh()?->rejection_comment);
        $this->assertSame(1, ActivityLog::query()->where('event', 'approval.rejected')->count());
    }

    public function test_a_rejected_document_can_be_submitted_again_as_a_new_round(): void
    {
        $document = $this->fakeDocument('250000');
        $head = User::factory()->withRole('department_head')->create();
        $this->approvals->start($document);
        $this->approvals->approve($document, $head);
        $this->approvals->reject($document, User::factory()->withRole('ops_head')->create(), 'Wrong supplier');

        $this->approvals->start($document);

        $steps = $this->approvals->steps($document);
        $this->assertCount(2, $steps);
        $this->assertSame([ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending], $steps->map(fn (ApprovalStep $step) => $step->status)->all());

        // The first-round approval does not count against the head in the new round.
        $this->approvals->approve($document, $head);
        $this->assertSame(ApprovalStepStatus::Waiting, $this->approvals->steps($document)[1]->status);
    }

    public function test_with_the_matrix_switched_off_there_is_one_step_anyone_with_the_permission_can_approve(): void
    {
        $settings = PurchasingSetting::current();
        $settings->features = [...$settings->featureMap(), PurchasingFeature::ApprovalMatrix->value => false];
        $settings->save();

        $document = $this->fakeDocument('5000000');
        $steps = $this->approvals->start($document);

        $this->assertCount(1, $steps);
        $this->assertNull($steps[0]->approver_role_id);

        $this->approvals->approve($document, User::factory()->withRole('finance')->create());
        $this->assertSame('approved', $document->fresh()?->status);
    }

    public function test_no_matching_rule_gives_one_open_step(): void
    {
        ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->where('min_amount', '>', 1)->update(['status' => 'archived']);

        $this->assertSame([null], $this->approvals->approverRoleIds($this->fakeDocument('75000')));
    }

    public function test_the_inbox_lists_steps_the_user_can_act_on_but_never_their_own_documents(): void
    {
        $head = User::factory()->withRole('department_head')->create();
        $otherHead = User::factory()->withRole('department_head')->create();
        $ops = User::factory()->withRole('ops_head')->create();

        $own = $this->fakeDocument('1000', $head);
        $theirs = $this->fakeDocument('2000');
        $request = $this->fakeDocument('3000', attributes: ['document_type' => 'purchase_request']);
        $big = $this->fakeDocument('2000000');
        foreach ([$own, $theirs, $request, $big] as $document) {
            $this->approvals->start($document);
        }

        $inbox = app(ApprovalInbox::class);
        $entries = $inbox->for($head);

        $this->assertSame([$theirs->id, $request->id], array_map(fn ($entry) => $entry->document->approvalDocumentId(), $entries));
        $this->assertSame(['purchase_request' => 1, 'purchase_order' => 1, 'vendor_return' => 0, 'over_receipt' => 0], $inbox->counts($entries));
        $this->assertCount(3, $inbox->for($otherHead));
        $this->assertSame([$big->id], array_map(fn ($entry) => $entry->document->approvalDocumentId(), $inbox->for($ops)));
        $this->assertSame([], $inbox->for(User::factory()->withRole('buyer')->create()));

        $admin = User::factory()->admin()->create();
        $this->assertCount(4, $inbox->for($admin));
    }

    public function test_unregistered_types_and_missing_documents_stay_out_of_the_inbox(): void
    {
        $document = $this->fakeDocument('1000', attributes: ['document_type' => 'vendor_return']);
        $this->approvals->start($document);

        $this->assertSame([], app(ApprovalInbox::class)->for(User::factory()->admin()->create()));
        $this->assertNull(app(ApprovalRegistry::class)->resolve($this->stepOf($document, 1)));
    }

    public function test_the_registry_only_accepts_approvable_models(): void
    {
        $this->expectException(InvalidArgumentException::class);

        app(ApprovalRegistry::class)->register(ApprovalDocumentType::Adjustment, User::class);
    }

    private function stepOf(FakeApprovalDocument $document, int $step): ApprovalStep
    {
        return $this->approvals->steps($document)->firstOrFail(fn (ApprovalStep $candidate): bool => $candidate->step === $step);
    }
}
