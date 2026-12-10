<?php

namespace App\Models;

use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property ApprovalDocumentType $document_type
 * @property int $document_id
 * @property int $revision
 * @property int $step
 * @property int|null $approver_role_id
 * @property int|null $assigned_user_id
 * @property int|null $approver_id
 * @property ApprovalStepStatus $status
 * @property string|null $comment
 * @property CarbonInterface|null $acted_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Role|null $approverRole
 * @property-read User|null $approver
 */
#[Fillable(['document_type', 'document_id', 'revision', 'step', 'approver_role_id', 'assigned_user_id', 'status'])]
class ApprovalStep extends Model
{
    /** @return BelongsTo<Role, $this> */
    public function approverRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'approver_role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_id');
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
            'approver_role_id' => 'integer',
            'assigned_user_id' => 'integer',
            'approver_id' => 'integer',
            'status' => ApprovalStepStatus::class,
            'acted_at' => 'datetime',
        ];
    }
}
