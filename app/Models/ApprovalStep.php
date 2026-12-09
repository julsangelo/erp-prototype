<?php

namespace App\Models;

use App\Approvals\ApproverType;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a document's approval round. The target is resolved once at submit: a step with
 * assigned_user_id waits for that person (assigned_as says whether as head, deputy or named user)
 * while they can still act on it; otherwise it is a role step (approver_role_id, or anyone with
 * the approve permission when null). A head or named-user step nobody could be assigned to "fell
 * back": it is a role step for its fallback role. An assigned step whose assignee can no longer act
 * (inactive, lost the permission, ...) is treated as a step of its fallback role; see ApprovalService.
 *
 * @property int $id
 * @property int $company_id
 * @property ApprovalDocumentType $document_type
 * @property int $document_id
 * @property int $revision
 * @property int $step
 * @property ApproverType $approver_type
 * @property int|null $approver_role_id
 * @property int|null $assigned_user_id
 * @property string|null $assigned_as
 * @property int|null $fallback_role_id
 * @property int|null $approver_id
 * @property ApprovalStepStatus $status
 * @property string|null $comment
 * @property CarbonInterface|null $acted_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Role|null $approverRole
 * @property-read User|null $assignedUser
 * @property-read Role|null $fallbackRole
 * @property-read User|null $approver
 */
#[Fillable(['document_type', 'document_id', 'revision', 'step', 'approver_type', 'approver_role_id', 'assigned_user_id', 'assigned_as', 'fallback_role_id', 'status'])]
class ApprovalStep extends Model
{
    public const string ASSIGNED_AS_HEAD = 'head';

    public const string ASSIGNED_AS_DEPUTY = 'deputy';

    public const string ASSIGNED_AS_USER = 'user';

    /**
     * The document's department, set by ApprovalService::steps() for "Head of PROD" labels. Not stored.
     */
    public ?Department $targetDepartment = null;

    /**
     * Whether the assignee can still act on the step, set by ApprovalService::steps(). Not stored.
     */
    public ?bool $assigneeAvailable = null;

    protected $attributes = [
        'approver_type' => ApproverType::Role->value,
    ];

    /** @return BelongsTo<Role, $this> */
    public function approverRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'approver_role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function assignedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    /** @return BelongsTo<Role, $this> */
    public function fallbackRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'fallback_role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
    }

    /** A head or named-user step that went to its fallback role because nobody could be assigned. */
    public function fellBack(): bool
    {
        return $this->approver_type !== ApproverType::Role && $this->assigned_user_id === null;
    }

    /**
     * The role that may act on an unassigned step (null = anyone with the approve permission).
     */
    public function effectiveRoleId(): ?int
    {
        return $this->approver_role_id ?? ($this->fellBack() ? $this->fallback_role_id : null);
    }

    /**
     * Who the step waits for, for timelines and the inbox: "Head of PROD: M. Reyes",
     * "Named: E. Bautista", "Finance approver (fallback)", "Head of PROD: M. Reyes – unavailable,
     * Finance approver (fallback)" or the role name. Null = any approver.
     */
    public function targetLabel(): ?string
    {
        if ($this->assigned_user_id !== null) {
            $assigned = $this->assignedLabel();

            if ($this->assigneeAvailable !== false) {
                return $assigned;
            }

            $fallback = $this->fallbackRole?->name;

            return $assigned.' – unavailable, '.($fallback === null ? 'any approver' : "{$fallback} (fallback)");
        }

        $roleId = $this->effectiveRoleId();
        $role = $roleId === null ? null : ($roleId === $this->approver_role_id ? $this->approverRole : $this->fallbackRole);

        if ($role === null) {
            return null;
        }

        return $this->fellBack() ? "{$role->name} (fallback)" : $role->name;
    }

    private function assignedLabel(): string
    {
        $name = $this->assignedUser->name ?? 'a former user';

        if ($this->approver_type !== ApproverType::DepartmentHead) {
            return "Named: {$name}";
        }

        $head = $this->targetDepartment === null ? 'Department head' : "Head of {$this->targetDepartment->code}";

        return $this->assigned_as === self::ASSIGNED_AS_DEPUTY ? "{$head} (deputy): {$name}" : "{$head}: {$name}";
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'document_type' => ApprovalDocumentType::class,
            'document_id' => 'integer',
            'revision' => 'integer',
            'step' => 'integer',
            'approver_type' => ApproverType::class,
            'approver_role_id' => 'integer',
            'assigned_user_id' => 'integer',
            'fallback_role_id' => 'integer',
            'approver_id' => 'integer',
            'status' => ApprovalStepStatus::class,
            'acted_at' => 'datetime',
        ];
    }
}
