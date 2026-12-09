<?php

namespace Tests\Feature\Purchasing;

use App\Approvals\ApprovalInbox;
use App\Approvals\ApprovalService;
use App\Approvals\ApproverType;
use App\Approvals\InboxEntry;
use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Department;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\UserStatus;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\Support\FakeApprovalDocument;
use Tests\Support\UsesFakeApprovalDocuments;
use Tests\TestCase;

/**
 * Departments 2: approval steps that target the head of the requesting department or a named
 * user, resolved once at submit, with a fallback role.
 */
class ApprovalStepTargetsTest extends TestCase
{
    use LazilyRefreshDatabase, UsesFakeApprovalDocuments;

    private ApprovalService $approvals;

    private Department $production;

    private User $head;

    private User $deputy;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerFakeApprovalDocuments();
        $this->approvals = app(ApprovalService::class);
        $this->head = User::factory()->withRole('department_head')->create(['name' => 'M. Reyes']);
        $this->deputy = User::factory()->withRole('department_head')->create(['name' => 'E. Bautista']);
        $this->production = Department::factory()->create([
            'code' => 'PROD',
            'name' => 'Production',
            'head_user_id' => $this->head->id,
            'deputy_user_id' => $this->deputy->id,
        ]);
    }

    public function test_a_head_step_is_assigned_to_the_head_of_the_documents_department(): void
    {
        $this->headMatrix();
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);

        [$step] = $this->approvals->start($document);

        $this->assertSame(ApproverType::DepartmentHead, $step->approver_type);
        $this->assertSame($this->head->id, $step->assigned_user_id);
        $this->assertNull($step->approver_role_id);
        $this->assertSame(Role::forKey('ops_head')->id, $step->fallback_role_id);
        $this->assertSame('Head of PROD: M. Reyes', $this->stepOf($document, 1)->targetLabel());
        $this->assertTrue($this->approvals->canAct($this->head, $this->stepOf($document, 1), $document));

        $this->approvals->approve($document, $this->head);
        $this->assertSame('approved', $document->fresh()?->status);
    }

    public function test_when_the_head_raised_the_document_the_deputy_gets_the_step(): void
    {
        $this->headMatrix();
        $document = $this->fakeDocument('1000', $this->head, ['department_id' => $this->production->id]);

        [$step] = $this->approvals->start($document);

        $this->assertSame($this->deputy->id, $step->assigned_user_id);
        $this->assertSame('Head of PROD (deputy): E. Bautista', $this->stepOf($document, 1)->targetLabel());
    }

    public function test_without_a_head_the_deputy_gets_the_step(): void
    {
        $this->headMatrix();
        $this->production->update(['head_user_id' => null]);
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);

        [$step] = $this->approvals->start($document);

        $this->assertSame($this->deputy->id, $step->assigned_user_id);
        $this->assertSame('Head of PROD: E. Bautista', $this->stepOf($document, 1)->targetLabel());
    }

    public function test_without_a_usable_head_or_deputy_the_step_falls_back_to_the_role(): void
    {
        $this->headMatrix();
        $this->production->update(['head_user_id' => null]);
        $this->deputy->update(['status' => UserStatus::Inactive]);
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);

        [$step] = $this->approvals->start($document);

        $this->assertSame(ApproverType::DepartmentHead, $step->approver_type);
        $this->assertNull($step->assigned_user_id);
        $this->assertSame(Role::forKey('ops_head')->id, $step->approver_role_id);
        $this->assertTrue($step->fellBack());
        $this->assertSame('Operations head (fallback)', $this->stepOf($document, 1)->targetLabel());

        // A fallen-back step is a role step: the fallback role acts, the department head role does not.
        $this->assertFalse($this->approvals->canAct($this->head, $this->stepOf($document, 1), $document));
        $this->assertTrue($this->approvals->canAct(User::factory()->withRole('ops_head')->create(), $this->stepOf($document, 1), $document));
    }

    public function test_a_head_without_the_documents_approve_permission_is_skipped(): void
    {
        $this->headMatrix();
        $this->head->update(['role_id' => Role::forKey('inventory_manager')->id]);
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);

        [$step] = $this->approvals->start($document);

        $this->assertSame($this->deputy->id, $step->assigned_user_id);
    }

    public function test_a_document_without_a_department_uses_the_requesters_department(): void
    {
        $this->headMatrix();
        $buyer = User::factory()->withRole('buyer')->create(['department_id' => $this->production->id]);
        $document = $this->fakeDocument('1000', $buyer);

        [$step] = $this->approvals->start($document);
        $this->assertSame($this->head->id, $step->assigned_user_id);

        $nobody = $this->fakeDocument('1000', User::factory()->withRole('buyer')->create());
        [$fallback] = $this->approvals->start($nobody);
        $this->assertNull($fallback->assigned_user_id);
        $this->assertSame(Role::forKey('ops_head')->id, $fallback->approver_role_id);
    }

    public function test_a_named_user_step_goes_to_that_user_or_falls_back_when_inactive(): void
    {
        $finance = User::factory()->withRole('finance')->create(['name' => 'L. Santos']);
        $this->matrix([['type' => ApproverType::User, 'user' => $finance->id, 'fallback' => 'ops_head']]);
        $document = $this->fakeDocument('1000');

        [$step] = $this->approvals->start($document);

        $this->assertSame(ApproverType::User, $step->approver_type);
        $this->assertSame($finance->id, $step->assigned_user_id);
        $this->assertSame('Named: L. Santos', $this->stepOf($document, 1)->targetLabel());

        $finance->update(['status' => UserStatus::Inactive]);
        $later = $this->fakeDocument('2000');
        [$fallback] = $this->approvals->start($later);

        $this->assertNull($fallback->assigned_user_id);
        $this->assertSame(Role::forKey('ops_head')->id, $fallback->approver_role_id);
        $this->assertSame('Operations head (fallback)', $this->stepOf($later, 1)->targetLabel());
    }

    public function test_an_assigned_step_is_refused_for_everyone_else_even_with_the_role_or_users_manage(): void
    {
        $this->headMatrix();
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);
        $this->approvals->start($document);
        $step = $this->stepOf($document, 1);

        foreach ([User::factory()->withRole('department_head')->create(), $this->deputy, User::factory()->admin()->create()] as $other) {
            $this->assertFalse($this->approvals->canAct($other, $step, $document));
        }

        $this->expectExceptionObject(new AuthorizationException('This step is assigned to M. Reyes.'));
        $this->approvals->approve($document, User::factory()->admin()->create());
    }

    public function test_the_assigned_user_still_needs_the_approve_permission(): void
    {
        $this->headMatrix();
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);
        $this->approvals->start($document);
        $this->head->update(['role_id' => Role::forKey('buyer')->id]);

        $this->expectExceptionObject(new AuthorizationException('You do not have permission to approve this document.'));
        $this->approvals->approve($document, $this->head->fresh() ?? $this->head);
    }

    public function test_maker_checker_still_applies_to_head_and_named_steps(): void
    {
        // Step 1 head of department, step 2 the same person by name: one person never gets two steps of a round.
        $this->matrix([
            ['type' => ApproverType::DepartmentHead, 'fallback' => 'ops_head'],
            ['type' => ApproverType::User, 'user' => $this->head->id, 'fallback' => 'department_head'],
        ]);
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);

        [$first, $second] = $this->approvals->start($document);

        $this->assertSame($this->head->id, $first->assigned_user_id);
        $this->assertNull($second->assigned_user_id);
        $this->assertSame(Role::forKey('department_head')->id, $second->approver_role_id);

        $this->approvals->approve($document, $this->head);

        // The head holds the fallback role of step 2, but already approved step 1.
        try {
            $this->approvals->approve($document, $this->head);
            $this->fail('One person approved both steps.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(ApprovalService::SECOND_STEP_MESSAGE, $exception->getMessage());
        }

        $this->approvals->approve($document, $this->deputy);
        $this->assertSame('approved', $document->fresh()?->status);

        // The creator is refused on a fallback role step they hold the role for.
        $this->matrix([['type' => ApproverType::User, 'user' => $this->head->id, 'fallback' => 'department_head']]);
        $own = $this->fakeDocument('1000', $this->head);
        [$step] = $this->approvals->start($own);
        $this->assertNull($step->assigned_user_id);

        try {
            $this->approvals->approve($own, $this->head);
            $this->fail('The creator approved their own document.');
        } catch (AuthorizationException $exception) {
            $this->assertSame(ApprovalService::CREATOR_MESSAGE, $exception->getMessage());
        }
    }

    public function test_users_manage_holders_still_act_on_fallback_role_steps(): void
    {
        $this->headMatrix();
        $this->production->update(['head_user_id' => null, 'deputy_user_id' => null]);
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);
        $this->approvals->start($document);

        $this->assertTrue($this->approvals->canAct(User::factory()->admin()->create(), $this->stepOf($document, 1), $document));
    }

    public function test_the_inbox_lists_assigned_steps_for_the_assignee_only(): void
    {
        $this->headMatrix();
        $assigned = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);
        $this->approvals->start($assigned);
        $this->production->update(['head_user_id' => null, 'deputy_user_id' => null]);
        $fallback = $this->fakeDocument('2000', attributes: ['department_id' => $this->production->id]);
        $this->approvals->start($fallback);
        $inbox = app(ApprovalInbox::class);
        $ids = fn (User $user): array => array_map(fn (InboxEntry $entry): int => $entry->document->approvalDocumentId(), $inbox->for($user));

        $this->assertSame([$assigned->id], $ids($this->head));
        $this->assertSame([], $ids($this->deputy));
        $this->assertSame([], $ids(User::factory()->withRole('department_head')->create()));
        $this->assertSame([$fallback->id], $ids(User::factory()->withRole('ops_head')->create()));
        $this->assertSame([$fallback->id], $ids(User::factory()->admin()->create()));

        $counts = $inbox->counts($inbox->for($this->head));
        $this->assertSame(1, $counts['purchase_order']);
        $this->assertSame(0, $counts['purchase_request']);
    }

    public function test_the_inbox_page_shows_the_resolved_target(): void
    {
        $this->withoutVite();
        $finance = User::factory()->withRole('finance')->create(['name' => 'L. Santos']);
        $this->matrix([
            ['type' => ApproverType::DepartmentHead, 'fallback' => 'ops_head'],
            ['type' => ApproverType::User, 'user' => $finance->id, 'fallback' => 'finance'],
        ]);
        $document = $this->fakeDocument('1000', attributes: ['department_id' => $this->production->id]);
        $this->approvals->start($document);

        $this->actingAs($this->head)
            ->get(route('purchasing.approvals.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('tabs.0.count', 1)
                ->where('items.0.approver_role', 'Head of PROD: M. Reyes')
                ->where('selected.steps.0.role_name', 'Head of PROD: M. Reyes')
                ->where('selected.steps.1.role_name', 'Named: L. Santos'));

        $this->actingAs($finance)
            ->get(route('purchasing.approvals.index'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('tabs.0.count', 0));
    }

    public function test_the_matrix_saves_head_and_named_user_steps(): void
    {
        $finance = User::factory()->withRole('finance')->create(['name' => 'L. Santos']);
        $ops = Role::forKey('ops_head')->id;
        $financeRole = Role::forKey('finance')->id;

        $this->actingAs(User::factory()->admin()->create())->put(route('purchasing.approval-rules.update'), [
            'document_type' => 'purchase_order',
            'bands' => [[
                'department_id' => null,
                'min_amount' => '0',
                'max_amount' => null,
                'approvers' => [
                    ['type' => 'department_head', 'fallback_role_id' => $ops, 'role_id' => $financeRole],
                    ['type' => 'user', 'user_id' => $finance->id, 'fallback_role_id' => $financeRole],
                    ['type' => 'role', 'role_id' => $ops, 'fallback_role_id' => $financeRole],
                ],
            ]],
        ])->assertSessionHasNoErrors();

        $rules = ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->where('status', 'active')->orderBy('step')->get();
        $this->assertSame([ApproverType::DepartmentHead, ApproverType::User, ApproverType::Role], $rules->pluck('approver_type')->all());
        // Fields that do not apply to a step's type are not stored.
        $this->assertSame([null, null, $ops], $rules->pluck('approver_role_id')->all());
        $this->assertSame([null, $finance->id, null], $rules->pluck('approver_user_id')->all());
        $this->assertSame([$ops, $financeRole, null], $rules->pluck('fallback_role_id')->all());

        $this->withoutVite();
        $this->get(route('purchasing.settings.edit'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('approvalMatrix.1.bands.0.approvers.0.label', 'Head of requesting department')
                ->where('approvalMatrix.1.bands.0.approvers.0.fallback_role_name', 'Operations head')
                ->where('approvalMatrix.1.bands.0.approvers.1.label', 'Named: L. Santos')
                ->where('approvalMatrix.1.bands.0.approvers.2.label', 'Operations head'));
    }

    public function test_the_matrix_validates_step_targets_on_the_right_fields(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $buyer = User::factory()->withRole('buyer')->create(['name' => 'J. Cruz']);
        $inactive = User::factory()->withRole('finance')->create(['name' => 'R. Lim', 'status' => UserStatus::Inactive]);
        $finance = User::factory()->withRole('finance')->create();
        $ops = Role::forKey('ops_head')->id;
        $put = fn (array $approvers, string $type = 'purchase_order') => $this->put(route('purchasing.approval-rules.update'), [
            'document_type' => $type,
            'bands' => [['department_id' => null, 'min_amount' => '0', 'max_amount' => null, 'approvers' => $approvers]],
        ]);

        $put([['type' => 'department_head'], ['type' => 'user', 'fallback_role_id' => $ops], ['type' => 'role']])
            ->assertSessionHasErrors([
                'bands.0.approvers.0.fallback_role_id' => 'Select a fallback role for when this person cannot approve.',
                'bands.0.approvers.1.user_id' => 'Select the person who approves this step.',
                'bands.0.approvers.2.role_id' => 'Select the approver role.',
            ]);
        $put([['type' => 'boss', 'role_id' => $ops]])
            ->assertSessionHasErrors(['bands.0.approvers.0.type' => 'Select who approves this step.']);
        $put([['type' => 'user', 'user_id' => $buyer->id, 'fallback_role_id' => $ops]])
            ->assertSessionHasErrors(['bands.0.approvers.0.user_id' => 'J. Cruz cannot approve purchase orders. Pick someone with the approve permission.']);
        // Finance approvers approve orders, not requests.
        $put([['type' => 'user', 'user_id' => $finance->id, 'fallback_role_id' => $ops]], 'purchase_request')
            ->assertSessionHasErrors(['bands.0.approvers.0.user_id']);
        $put([['type' => 'user', 'user_id' => $inactive->id, 'fallback_role_id' => $ops]])
            ->assertSessionHasErrors(['bands.0.approvers.0.user_id' => 'R. Lim is not an active user. Pick someone else.']);
        $put([['type' => 'user', 'user_id' => $finance->id, 'fallback_role_id' => $ops], ['type' => 'user', 'user_id' => $finance->id, 'fallback_role_id' => $ops]])
            ->assertSessionHasErrors(['bands.0.approvers' => 'Pick a different person for each step.']);

        $this->assertSame(5, ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->where('status', 'active')->count());
    }

    /** Purchase orders: one "Head of requesting department" step, Operations head as the fallback. */
    private function headMatrix(): void
    {
        $this->matrix([['type' => ApproverType::DepartmentHead, 'fallback' => 'ops_head']]);
    }

    /**
     * Replace the purchase-order matrix with one any-amount band of the given steps.
     *
     * @param  list<array{type: ApproverType, role?: string, user?: int, fallback?: string}>  $steps
     */
    private function matrix(array $steps): void
    {
        ApprovalRule::query()->where('document_type', ApprovalDocumentType::PurchaseOrder)->update(['status' => 'archived']);

        foreach ($steps as $position => $step) {
            ApprovalRule::factory()->create([
                'step' => $position + 1,
                'approver_type' => $step['type'],
                'approver_role_id' => isset($step['role']) ? Role::forKey($step['role'])->id : null,
                'approver_user_id' => $step['user'] ?? null,
                'fallback_role_id' => isset($step['fallback']) ? Role::forKey($step['fallback'])->id : null,
            ]);
        }
    }

    private function stepOf(FakeApprovalDocument $document, int $step): ApprovalStep
    {
        return $this->approvals->steps($document)->firstOrFail(fn (ApprovalStep $candidate): bool => $candidate->step === $step);
    }
}
