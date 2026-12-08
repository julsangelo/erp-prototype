<?php

namespace App\Models;

use App\Approvals\Approvable;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Purchasing\VendorReturnService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property int $supplier_id
 * @property int $purchase_order_id
 * @property int|null $stock_document_id
 * @property ReturnSettlement $settlement
 * @property VendorReturnStatus $status
 * @property string $reason
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property CarbonInterface|null $submitted_at
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $shipped_at
 * @property CarbonInterface|null $settled_at
 * @property CarbonInterface|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Supplier|null $supplier
 * @property-read PurchaseOrder|null $order
 * @property-read StockDocument|null $stockDocument
 * @property-read User|null $creator
 * @property-read Collection<int, VendorReturnLine> $lines
 * @property-read Collection<int, DebitMemo> $debitMemos
 */
class VendorReturn extends Model implements Approvable
{
    protected $attributes = [
        'status' => 'draft',
    ];

    public function approvalDocumentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::VendorReturn;
    }

    public function approvalDocumentId(): int
    {
        return $this->id;
    }

    public function approvalRevision(): int
    {
        return 1;
    }

    /** VAT-inclusive value of the returned goods. */
    public function approvalAmount(): string
    {
        return app(VendorReturnService::class)->totals($this)['total'];
    }

    public function approvalDepartmentId(): ?int
    {
        return $this->order?->department_id;
    }

    /** @return list<int> */
    public function approvalBlockedUserIds(): array
    {
        return array_values(array_unique(array_filter(
            [$this->created_by, $this->submitted_by],
            fn (?int $id): bool => $id !== null,
        )));
    }

    public function approvalLabel(): string
    {
        $supplier = $this->supplier;

        return $supplier === null ? $this->number : "{$this->number} · {$supplier->name}";
    }

    public function approvalUrl(): string
    {
        return route('purchasing.returns.show', $this);
    }

    public function onFullyApproved(User $approver): void
    {
        app(VendorReturnService::class)->applyApproval($this, $approver);
    }

    public function onRejected(User $approver, string $comment): void
    {
        app(VendorReturnService::class)->applyRejection($this, $approver, $comment);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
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

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<VendorReturnLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(VendorReturnLine::class)->orderBy('id');
    }

    /** @return HasMany<DebitMemo, $this> */
    public function debitMemos(): HasMany
    {
        return $this->hasMany(DebitMemo::class)->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'supplier_id' => 'integer',
            'purchase_order_id' => 'integer',
            'stock_document_id' => 'integer',
            'settlement' => ReturnSettlement::class,
            'status' => VendorReturnStatus::class,
            'created_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_at' => 'datetime',
            'shipped_at' => 'datetime',
            'settled_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_by' => 'integer',
        ];
    }
}
