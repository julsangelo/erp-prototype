<?php

namespace App\Models;

use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\ApprovalRuleFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of one amount band of the approval matrix.
 *
 * @property int $id
 * @property int $company_id
 * @property ApprovalDocumentType $document_type
 * @property int|null $department_id
 * @property string $min_amount
 * @property string|null $max_amount
 * @property int $step
 * @property int $approver_role_id
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Role|null $approverRole
 * @property-read Department|null $department
 */
#[Fillable(['document_type', 'department_id', 'min_amount', 'max_amount', 'step', 'approver_role_id', 'status'])]
class ApprovalRule extends Model
{
    /** @use HasFactory<ApprovalRuleFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => RecordStatus::Active->value,
    ];

    /** @return BelongsTo<Role, $this> */
    public function approverRole(): BelongsTo
    {
        return $this->belongsTo(Role::class, 'approver_role_id');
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
            'approver_role_id' => 'integer',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
        ];
    }
}
