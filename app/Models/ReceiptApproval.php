<?php

namespace App\Models;

use App\Approvals\Approvable;
use App\Approvals\CanBecomeStale;
use App\Inventory\Enums\DocumentStatus;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ReceiptApprovalStatus;
use App\Purchasing\ReceiptApprovalService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An over-receipt waiting for approval: the goods receipt draft that exceeds the tolerance and the lines
 * that do. Approving it lets that draft post (up to the approved cumulative qty).
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_order_id
 * @property int $stock_document_id
 * @property list<array{purchase_order_line_id: int, qty: string, cumulative: string, excess_qty: string, excess_pct: string}> $lines
 * @property string $amount
 * @property ReceiptApprovalStatus $status
 * @property int|null $requested_by
 * @property int|null $submitted_by
 * @property CarbonInterface|null $submitted_at
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseOrder|null $order
 * @property-read StockDocument|null $stockDocument
 */
class ReceiptApproval extends Model implements Approvable, CanBecomeStale
{
    protected $attributes = [
        'status' => 'for_approval',
    ];

    public function approvalDocumentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::OverReceipt;
    }

    public function approvalDocumentId(): int
    {
        return $this->id;
    }

    public function approvalRevision(): int
    {
        return 1;
    }

    /** Value of the excess qty, so a bigger over-receipt can need a higher approver. */
    public function approvalAmount(): string
    {
        return $this->amount;
    }

    public function approvalDepartmentId(): ?int
    {
        return $this->order?->department_id;
    }

    /** @return list<int> the requester, the submitter and whoever created, last edited or submitted the receipt draft */
    public function approvalBlockedUserIds(): array
    {
        $document = $this->stockDocument;

        return array_values(array_unique(array_filter(
            [$this->requested_by, $this->submitted_by, $document?->created_by, $document?->updated_by, $document?->submitted_by],
            fn (?int $id): bool => $id !== null,
        )));
    }

    /** A waiting request whose receipt was cancelled or posted (Inventory does not tell approvals about it). */
    public function approvalIsStale(): bool
    {
        return $this->status === ReceiptApprovalStatus::ForApproval
            && $this->stockDocument?->status !== DocumentStatus::Draft;
    }

    public function onApprovalStale(): void
    {
        app(ReceiptApprovalService::class)->cancelStale($this);
    }

    public function approvalLabel(): string
    {
        return "{$this->stockDocument?->number} · {$this->order?->number}";
    }

    public function approvalUrl(): string
    {
        return route('inventory.documents.show', $this->stock_document_id);
    }

    public function onFullyApproved(User $approver): void
    {
        app(ReceiptApprovalService::class)->applyApproval($this, $approver);
    }

    public function onRejected(User $approver, string $comment): void
    {
        app(ReceiptApprovalService::class)->applyRejection($this, $approver, $comment);
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function stockDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'purchase_order_id' => 'integer',
            'stock_document_id' => 'integer',
            'lines' => 'array',
            'amount' => 'decimal:4',
            'status' => ReceiptApprovalStatus::class,
            'requested_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }
}
