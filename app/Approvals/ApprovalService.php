<?php

namespace App\Approvals;

use App\Models\ApprovalRule;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\Department;
use App\Models\PurchasingSetting;
use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use App\UserStatus;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Generic approval engine shared by every module: builds the approval steps of a document
 * from the approval matrix and moves them along as people approve or reject.
 */
class ApprovalService
{
    public const string CREATOR_MESSAGE = 'The person who created this document cannot approve it.';

    public const string SECOND_STEP_MESSAGE = 'You already approved an earlier step of this document. Another person must approve this step.';

    /**
     * Holders of this permission may act on any ROLE step regardless of its approver role (never on their own
     * documents). Steps assigned to a person (department head, named user) wait for that person only.
     */
    private const string ADMIN_FALLBACK = 'users.manage';

    /** Assignee columns needed to tell whether the assignee can still act (see assigneeAvailable()). */
    public const string ASSIGNEE_COLUMNS = 'id,name,status,setup_pending,role_id';

    /** @var array<int, Department> departments for step labels, by id */
    private array $labelDepartments = [];

    /**
     * Create the approval steps of a document: the first step waits, later steps are pending.
     *
     * @return list<ApprovalStep>
     */
    public function start(Approvable $document, ?int $assignedUserId = null): array
    {
        return DB::transaction(function () use ($document, $assignedUserId): array {
            $open = $this->documentQuery($document, anyRevision: true)
                ->whereIn('status', [ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending])
                ->lockForUpdate()
                ->exists();

            if ($open) {
                throw ValidationException::withMessages(['approval' => 'This document is already waiting for approval.']);
            }

            $companyId = Company::current()->id;
            $steps = [];

            if ($document instanceof AssignedApprovable) {
                if ($assignedUserId === null) {
                    throw ValidationException::withMessages(['approval' => 'Assign an eligible reviewer before submitting this request.']);
                }

                $targets = [[
                    'approver_type' => ApproverType::User,
                    'approver_role_id' => null,
                    'assigned_user_id' => $assignedUserId,
                    'assigned_as' => ApprovalStep::ASSIGNED_AS_USER,
                    'fallback_role_id' => null,
                ]];
            } else {
                $targets = [];
                $assigned = [];

                foreach ($this->stepRules($document) as $rule) {
                    $target = $this->resolveTarget($document, $rule, $assigned);
                    $targets[] = $target;

                    if ($target['assigned_user_id'] !== null) {
                        $assigned[] = $target['assigned_user_id'];
                    }
                }
            }

            foreach ($targets as $position => $target) {
                $step = new ApprovalStep([
                    'document_type' => $document->approvalDocumentType(),
                    'document_id' => $document->approvalDocumentId(),
                    'revision' => $document->approvalRevision(),
                    'step' => $position + 1,
                    ...$target,
                    'status' => $position === 0 ? ApprovalStepStatus::Waiting : ApprovalStepStatus::Pending,
                ]);
                $step->company_id = $companyId;
                $step->save();
                $steps[] = $step;
            }

            if (! $document instanceof AssignedApprovable) {
                ActivityLogger::record('approval.started', $this->subject($document), "Sent {$document->approvalLabel()} for approval.", [
                    ...$this->context($document),
                    'amount' => $document->approvalAmount(),
                    'steps' => count($steps),
                ]);
            }

            return $steps;
        }, attempts: 3);
    }

    /**
     * Role of each step, in order: the approver role of role steps, the fallback role of head and
     * named-user steps. One step with no role when the approval matrix is switched off or no rule
     * covers the amount.
     *
     * @return list<int|null>
     */
    public function approverRoleIds(Approvable $document): array
    {
        return array_map(
            fn (?ApprovalRule $rule): ?int => $rule === null ? null : ($rule->approver_type === ApproverType::Role ? $rule->approver_role_id : $rule->fallback_role_id),
            $this->stepRules($document),
        );
    }

    /**
     * The matrix rule of each step, in order. One step without a rule (anyone with the approve
     * permission) when the approval matrix is switched off or no rule covers the amount.
     *
     * @return list<ApprovalRule|null>
     */
    public function stepRules(Approvable $document): array
    {
        if (! PurchasingSetting::current()->enabled(PurchasingFeature::ApprovalMatrix)) {
            return [null];
        }

        $amount = BigDecimal::of($document->approvalAmount());
        $departmentId = $document->approvalDepartmentId();

        $matching = ApprovalRule::query()
            ->where('company_id', Company::current()->id)
            ->where('document_type', $document->approvalDocumentType())
            ->where('status', RecordStatus::Active)
            ->where(fn (Builder $query) => $query
                ->whereNull('department_id')
                ->when($departmentId !== null, fn (Builder $query) => $query->orWhere('department_id', $departmentId)))
            ->orderBy('id')
            ->get()
            ->filter(fn (ApprovalRule $rule): bool => $amount->isGreaterThanOrEqualTo($rule->min_amount)
                && ($rule->max_amount === null || $amount->isLessThanOrEqualTo($rule->max_amount)));

        // Department-specific rules win over "any department" rules.
        $specific = $matching->filter(fn (ApprovalRule $rule): bool => $rule->department_id !== null);
        $rules = $specific->isNotEmpty() ? $specific : $matching;

        if ($rules->isEmpty()) {
            return [null];
        }

        // One approver per step; the narrowest band (highest minimum) wins if bands overlap.
        $byStep = [];

        foreach ($rules->sort(fn (ApprovalRule $a, ApprovalRule $b): int => BigDecimal::of($b->min_amount)->compareTo($a->min_amount)) as $rule) {
            $byStep[$rule->step] ??= $rule;
        }

        ksort($byStep);

        return array_values($byStep);
    }

    /**
     * Resolve the target of one step at submit.
     *
     * Head of requesting department: the head of the document's department (the requester's department when
     * the document has none; an archived department has no head); the deputy when there is no head or the head
     * may not approve it (requester, creator, inactive, no approve permission, already assigned an earlier step
     * of this round); the fallback role when the deputy cannot either. Named user: that user, else the fallback
     * role.
     *
     * @param  list<int>  $alreadyAssigned  users assigned to earlier steps of the round (one person, one step)
     * @return array{approver_type: ApproverType, approver_role_id: int|null, assigned_user_id: int|null, assigned_as: string|null, fallback_role_id: int|null}
     */
    private function resolveTarget(Approvable $document, ?ApprovalRule $rule, array $alreadyAssigned): array
    {
        if ($rule === null || $rule->approver_type === ApproverType::Role) {
            return ['approver_type' => ApproverType::Role, 'approver_role_id' => $rule?->approver_role_id, 'assigned_user_id' => null, 'assigned_as' => null, 'fallback_role_id' => null];
        }

        $candidates = [ApprovalStep::ASSIGNED_AS_USER => $rule->approver_user_id];

        if ($rule->approver_type === ApproverType::DepartmentHead) {
            $department = $this->departmentFor($document);
            $active = $department !== null && $department->status === RecordStatus::Active;
            $candidates = $active
                ? [ApprovalStep::ASSIGNED_AS_HEAD => $department->head_user_id, ApprovalStep::ASSIGNED_AS_DEPUTY => $department->deputy_user_id]
                : [];
        }

        $blocked = [...$this->blockedUserIds($document), ...$alreadyAssigned];

        foreach ($candidates as $as => $userId) {
            if ($userId !== null && ! in_array($userId, $blocked, true) && $this->mayApprove(User::query()->find($userId), $document)) {
                return ['approver_type' => $rule->approver_type, 'approver_role_id' => null, 'assigned_user_id' => $userId, 'assigned_as' => $as, 'fallback_role_id' => $rule->fallback_role_id];
            }
        }

        return ['approver_type' => $rule->approver_type, 'approver_role_id' => $rule->fallback_role_id, 'assigned_user_id' => null, 'assigned_as' => null, 'fallback_role_id' => $rule->fallback_role_id];
    }

    /** Active and holding the document type's approve permission. */
    private function mayApprove(?User $user, Approvable $document): bool
    {
        return $user !== null
            && $user->status === UserStatus::Active
            && $user->hasPermission($document->approvalDocumentType()->approvePermission());
    }

    /**
     * People who may never approve the document: its blocked users plus its requester.
     *
     * @return list<int>
     */
    private function blockedUserIds(Approvable $document): array
    {
        $requesterId = $this->requesterId($document);

        return $requesterId === null ? $document->approvalBlockedUserIds() : [...$document->approvalBlockedUserIds(), $requesterId];
    }

    private function requesterId(Approvable $document): ?int
    {
        return $document instanceof HasApprovalRequester
            ? $document->approvalRequesterId()
            : ($document->approvalBlockedUserIds()[0] ?? null);
    }

    /**
     * Whether the assignee of an assigned step can still act on it: active, holding the approve permission,
     * not the document's creator or requester, and not the approver of an earlier step of this round. When
     * not, the step is treated as a step of its fallback role (anyone with the permission without one).
     */
    public function assigneeAvailable(ApprovalStep $step, Approvable $document): bool
    {
        if ($step->assigned_user_id === null) {
            return false;
        }

        $assignee = $step->assignedUser;

        if (in_array($step->assigned_user_id, $this->blockedUserIds($document), true)
            || ! $this->mayApprove($assignee, $document)
            || ($document instanceof AssignedApprovable && ($assignee === null || ! $document->permitsAssignedApprover($assignee)))) {
            return false;
        }

        return ! $this->roundQuery($step)
            ->where('id', '!=', $step->id)
            ->where('status', ApprovalStepStatus::Approved)
            ->where('approver_id', $step->assigned_user_id)
            ->exists();
    }

    /**
     * The department whose head approves "Head of requesting department" steps: the document's own
     * department, else the requester's department.
     */
    public function departmentFor(Approvable $document): ?Department
    {
        $departmentId = $document->approvalDepartmentId();

        if ($departmentId === null) {
            $requesterId = $this->requesterId($document);
            $departmentId = $requesterId === null ? null : User::query()->whereKey($requesterId)->value('department_id');
        }

        if ($departmentId === null) {
            return null;
        }

        return Department::query()
            ->where('company_id', Company::current()->id)
            ->whereKey((int) $departmentId)
            ->first();
    }

    public function canAct(User $user, ApprovalStep $step, Approvable $document): bool
    {
        if ($step->status !== ApprovalStepStatus::Waiting) {
            return false;
        }

        try {
            $this->authorize($user, $step, $document);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    /**
     * @throws AuthorizationException with the reason the user may not act on the step
     */
    public function authorize(User $user, ApprovalStep $step, Approvable $document): void
    {
        if (in_array($user->id, $document->approvalBlockedUserIds(), true)) {
            throw new AuthorizationException(self::CREATOR_MESSAGE);
        }

        if (! $user->hasPermission($step->document_type->approvePermission())) {
            throw new AuthorizationException('You do not have permission to approve this document.');
        }

        if ($document instanceof AssignedApprovable) {
            if ($step->assigned_user_id !== $user->id
                || ! $this->assigneeAvailable($step, $document)
                || ! $document->permitsAssignedApprover($user)) {
                throw new AuthorizationException('Only an eligible reviewer assigned to this step may decide it.');
            }

            return;
        }

        if ($step->assigned_user_id !== null && $this->assigneeAvailable($step, $document)) {
            if ($step->assigned_user_id !== $user->id) {
                $name = $step->assignedUser->name ?? 'another person';

                throw new AuthorizationException("This step is assigned to {$name}.");
            }
        } else {
            // Role steps, fallen-back steps, and assigned steps whose assignee can no longer act (fallback role).
            $roleId = $step->assigned_user_id !== null ? $step->fallback_role_id : $step->effectiveRoleId();

            if ($roleId !== null && $roleId !== $user->role_id && ! $user->hasPermission(self::ADMIN_FALLBACK)) {
                $roleName = Role::query()->whereKey($roleId)->value('name') ?? 'different role';

                throw new AuthorizationException("This step must be approved by a {$roleName}.");
            }
        }

        $alreadyApproved = $this->roundQuery($step)
            ->where('id', '!=', $step->id)
            ->where('status', ApprovalStepStatus::Approved)
            ->where('approver_id', $user->id)
            ->exists();

        if ($alreadyApproved) {
            throw new AuthorizationException(self::SECOND_STEP_MESSAGE);
        }
    }

    /**
     * Approve the waiting step; the next pending step starts waiting. After the last step
     * the document's onFullyApproved() runs in the same transaction.
     */
    public function approve(Approvable $document, User $user, ?string $comment = null, ?ApprovalStep $expected = null): ApprovalStep
    {
        $this->refuseIfStale($document);

        return DB::transaction(function () use ($document, $user, $comment, $expected): ApprovalStep {
            $step = $this->waitingStep($document, $expected);
            $this->authorize($user, $step, $document);

            $this->act($step, $user, ApprovalStepStatus::Approved, $comment);

            $next = $this->roundQuery($step)
                ->where('status', ApprovalStepStatus::Pending)
                ->orderBy('step')
                ->lockForUpdate()
                ->first();

            if ($next !== null) {
                $next->status = ApprovalStepStatus::Waiting;
                $next->save();
            }

            if (! $document instanceof AssignedApprovable) {
                ActivityLogger::record('approval.approved', $this->subject($document), "Approved step {$step->step} of {$document->approvalLabel()}.", [
                    ...$this->context($document),
                    'step' => $step->step,
                    'comment' => $step->comment,
                    'fully_approved' => $next === null,
                ]);
            }

            if ($next === null) {
                $document->onFullyApproved($user);
            }

            return $step;
        }, attempts: 3);
    }

    /**
     * Reject the waiting step (a comment is required); remaining steps are skipped and
     * the document's onRejected() runs in the same transaction.
     */
    public function reject(Approvable $document, User $user, string $comment, ?ApprovalStep $expected = null): ApprovalStep
    {
        $comment = trim($comment);

        if ($comment === '') {
            throw ValidationException::withMessages(['comment' => 'Give a reason for rejecting.']);
        }

        $this->refuseIfStale($document);

        return DB::transaction(function () use ($document, $user, $comment, $expected): ApprovalStep {
            $step = $this->waitingStep($document, $expected);
            $this->authorize($user, $step, $document);

            $this->act($step, $user, ApprovalStepStatus::Rejected, $comment);

            $this->roundQuery($step)
                ->where('status', ApprovalStepStatus::Pending)
                ->update(['status' => ApprovalStepStatus::Skipped->value, 'updated_at' => now()]);

            if (! $document instanceof AssignedApprovable) {
                ActivityLogger::record('approval.rejected', $this->subject($document), "Rejected {$document->approvalLabel()} at step {$step->step}.", [
                    ...$this->context($document),
                    'step' => $step->step,
                    'comment' => $comment,
                ]);
            }

            $document->onRejected($user, $comment);

            return $step;
        }, attempts: 3);
    }

    /**
     * Steps of the document's latest approval round for its current revision, in step order.
     *
     * @return Collection<int, ApprovalStep>
     */
    public function steps(Approvable $document): Collection
    {
        $roundStart = $this->documentQuery($document)->where('step', 1)->max('id');

        if ($roundStart === null) {
            return new Collection;
        }

        $steps = $this->documentQuery($document)
            ->where('id', '>=', $roundStart)
            ->with(['approverRole:id,name', 'fallbackRole:id,name', 'assignedUser:'.self::ASSIGNEE_COLUMNS, 'approver:id,name'])
            ->orderBy('step')
            ->get();

        $department = $steps->contains(fn (ApprovalStep $step): bool => $step->approver_type === ApproverType::DepartmentHead)
            ? $this->labelDepartment($document)
            : null;

        foreach ($steps as $step) {
            $step->targetDepartment = $department;

            if ($step->assigned_user_id !== null && in_array($step->status, [ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending], true)) {
                $step->assigneeAvailable = $this->assigneeAvailable($step, $document);
            }
        }

        return $steps;
    }

    /**
     * The department for "Head of PROD" labels, remembered per department for the life of this service
     * (one request), so an inbox page does not load the same department once per entry.
     */
    private function labelDepartment(Approvable $document): ?Department
    {
        $departmentId = $document->approvalDepartmentId();

        if ($departmentId !== null && array_key_exists($departmentId, $this->labelDepartments)) {
            return $this->labelDepartments[$departmentId];
        }

        $department = $this->departmentFor($document);

        if ($department !== null) {
            $this->labelDepartments[$department->id] = $department;
        }

        return $department;
    }

    /**
     * A stale document (its subject changed outside the engine) is cancelled and its open steps skipped, in a
     * transaction of its own so the cancellation survives the refusal.
     *
     * @throws ValidationException always when the document is stale
     */
    private function refuseIfStale(Approvable $document): void
    {
        if (! $document instanceof CanBecomeStale || ! $document->approvalIsStale()) {
            return;
        }

        DB::transaction(function () use ($document): void {
            $this->documentQuery($document, anyRevision: true)
                ->whereIn('status', [ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending])
                ->update(['status' => ApprovalStepStatus::Skipped->value, 'updated_at' => now()]);

            $document->onApprovalStale();
        });

        throw ValidationException::withMessages(['approval' => "{$document->approvalLabel()} no longer needs approval, so the request was cancelled."]);
    }

    private function waitingStep(Approvable $document, ?ApprovalStep $expected): ApprovalStep
    {
        $step = $this->documentQuery($document)
            ->where('status', ApprovalStepStatus::Waiting)
            ->orderBy('step')
            ->lockForUpdate()
            ->first();

        if ($step === null || ($expected !== null && $expected->id !== $step->id)) {
            throw ValidationException::withMessages(['approval' => 'This step is no longer waiting for approval.']);
        }

        return $step;
    }

    private function act(ApprovalStep $step, User $user, ApprovalStepStatus $status, ?string $comment): void
    {
        $comment = $comment === null ? null : trim($comment);

        $step->status = $status;
        $step->approver_id = $user->id;
        $step->comment = $comment === '' ? null : $comment;
        $step->acted_at = now();
        $step->save();
    }

    /** @return Builder<ApprovalStep> */
    private function documentQuery(Approvable $document, bool $anyRevision = false): Builder
    {
        return ApprovalStep::query()
            ->where('company_id', Company::current()->id)
            ->where('document_type', $document->approvalDocumentType())
            ->where('document_id', $document->approvalDocumentId())
            ->when(! $anyRevision, fn (Builder $query) => $query->where('revision', $document->approvalRevision()));
    }

    /**
     * Steps of the same approval round as the given step. A document that is rejected and
     * submitted again on the same revision starts a new round at a new step 1.
     *
     * @return Builder<ApprovalStep>
     */
    private function roundQuery(ApprovalStep $step): Builder
    {
        $base = fn (): Builder => ApprovalStep::query()
            ->where('company_id', $step->company_id)
            ->where('document_type', $step->document_type)
            ->where('document_id', $step->document_id)
            ->where('revision', $step->revision);

        $roundStart = $base()->where('step', 1)->where('id', '<=', $step->id)->max('id');
        $nextRound = $base()->where('step', 1)->where('id', '>', $step->id)->min('id');

        return $base()
            ->where('id', '>=', $roundStart ?? $step->id)
            ->when($nextRound !== null, fn (Builder $query) => $query->where('id', '<', $nextRound));
    }

    private function subject(Approvable $document): ?Model
    {
        return $document instanceof Model ? $document : null;
    }

    /** @return array{document_type: string, document_id: int, revision: int} */
    private function context(Approvable $document): array
    {
        return [
            'document_type' => $document->approvalDocumentType()->value,
            'document_id' => $document->approvalDocumentId(),
            'revision' => $document->approvalRevision(),
        ];
    }
}
