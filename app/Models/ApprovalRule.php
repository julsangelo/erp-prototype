<?php

namespace App\Models;

use App\Approvals\ApproverType;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\ApprovalRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of one amount band of the approval matrix. The step targets a role, the head of the
 * requesting department or a named user; the last two fall back to fallback_role_id.
 *
 * @property int $id
 * @property int $company_id
 * @property ApprovalDocumentType $document_type
 * @property int|null $department_id
 * @property string $min_amount
 * @property string|null $max_amount
 * @property int $step
 * @property ApproverType $approver_type
 * @property int|null $approver_role_id
 * @property int|null $approver_user_id
 * @property int|null $fallback_role_id
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Role|null $approverRole
 * @property-read User|null $approverUser
 * @property-read Role|null $fallbackRole
 * @property-read Department|null $department
 */
#[Fillable(['document_type', 'department_id', 'min_amount', 'max_amount', 'step', 'approver_type', 'approver_role_id', 'approver_user_id', 'fallback_role_id', 'status'])]
class ApprovalRule extends Model
{
    /** @use HasFactory<ApprovalRuleFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => RecordStatus::Active->value,
        'approver_type' => ApproverType::Role->value,
    ];

    /** @return BelongsTo<Role, $this> */
    public function approverRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'approver_role_id');
    }

    /** @return BelongsTo<User, $this> */
    public function approverUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approver_user_id');
    }

    /** @return BelongsTo<Role, $this> */
    public function fallbackRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'fallback_role_id');
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'document_type' => ApprovalDocumentType::class,
            'department_id' => 'integer',
            'min_amount' => 'decimal:4',
            'max_amount' => 'decimal:4',
            'step' => 'integer',
            'approver_type' => ApproverType::class,
            'approver_role_id' => 'integer',
            'approver_user_id' => 'integer',
            'fallback_role_id' => 'integer',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
        ];
    }
}
