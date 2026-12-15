<?php

namespace App\Models;

use App\Approvals\Approvable;
use App\Approvals\HasApprovalRequester;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\PurchaseRequestSource;
use App\Purchasing\Enums\PurchaseRequestStatus;
use App\Purchasing\PurchaseRequestService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property PurchaseRequestSource $source
 * @property PurchaseRequestStatus $status
 * @property int|null $department_id
 * @property CarbonInterface|null $needed_by
 * @property string|null $notes
 * @property int|null $requested_by
 * @property CarbonInterface|null $submitted_at
 * @property int|null $submitted_by
 * @property int|null $approved_by
 * @property CarbonInterface|null $approved_at
 * @property string|null $rejection_comment
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Department|null $department
 * @property-read User|null $requester
 * @property-read Collection<int, PurchaseRequestLine> $lines
 */
#[Fillable(['department_id', 'needed_by', 'notes'])]
class PurchaseRequest extends Model implements Approvable, HasApprovalRequester
{
    protected $attributes = [
        'source' => 'manual',
        'status' => 'draft',
    ];

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return HasMany<PurchaseRequestLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseRequestLine::class, 'request_id')->orderBy('line_no');
    }

    public function isDraft(): bool
    {
        return $this->status === PurchaseRequestStatus::Draft;
    }

    /** Estimated value: Σ qty × est_unit_cost, each line rounded to 4 dp, as a decimal string. */
    public function estimatedTotal(): string
    {
        $total = BigDecimal::zero();

        foreach ($this->lines as $line) {
            if ($line->est_unit_cost !== null) {
                $total = $total->plus(
                    BigDecimal::of($line->qty)->multipliedBy($line->est_unit_cost)->toScale(4, RoundingMode::HalfUp),
                );
            }
        }

        return (string) $total->toScale(4, RoundingMode::HalfUp);
    }

    public function approvalDocumentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::PurchaseRequest;
    }

    public function approvalDocumentId(): int
    {
        return $this->id;
    }

    public function approvalRevision(): int
    {
        return 1;
    }

    public function approvalAmount(): string
    {
        return $this->estimatedTotal();
    }

    public function approvalDepartmentId(): ?int
    {
        return $this->department_id;
    }

    /** Who asked for the goods: the requester, else whoever created the request. */
    public function approvalRequesterId(): ?int
    {
        return $this->requested_by ?? $this->created_by;
    }

    /**
     * The request's creator, requester and submitter.
     *
     * @return list<int>
     */
    public function approvalBlockedUserIds(): array
    {
        return array_values(array_unique(array_filter(
            [$this->created_by, $this->requested_by, $this->submitted_by],
            fn (?int $id): bool => $id !== null,
        )));
    }

    public function approvalLabel(): string
    {
        return $this->number;
    }

    public function approvalUrl(): string
    {
        return route('purchasing.requests.show', $this, false);
    }

    public function onFullyApproved(User $approver): void
    {
        app(PurchaseRequestService::class)->markApproved($this, $approver);
    }

    public function onRejected(User $approver, string $comment): void
    {
        app(PurchaseRequestService::class)->markRejected($this, $approver, $comment);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'source' => PurchaseRequestSource::class,
            'status' => PurchaseRequestStatus::class,
            'department_id' => 'integer',
            'needed_by' => 'date',
            'requested_by' => 'integer',
            'submitted_at' => 'datetime',
            'submitted_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
