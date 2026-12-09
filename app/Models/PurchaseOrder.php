<?php

namespace App\Models;

use App\Approvals\Approvable;
use App\Approvals\HasApprovalRequester;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\RevisionStatus;
use App\Purchasing\PurchaseOrderService;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property int $supplier_id
 * @property int $revision
 * @property int|null $pending_revision
 * @property PurchaseOrderStatus $status
 * @property CarbonInterface $order_date
 * @property CarbonInterface|null $expected_date
 * @property int|null $department_id
 * @property int|null $ship_to_location_id
 * @property int $buyer_id
 * @property int|null $rfq_quote_id
 * @property string $currency
 * @property string $fx_rate
 * @property bool $prices_include_vat
 * @property int $payment_terms_days
 * @property MatchMode $match_mode
 * @property string|null $notes
 * @property bool $is_dropship
 * @property string|null $dropship_customer_name
 * @property string|null $dropship_contact
 * @property string|null $dropship_phone
 * @property string|null $dropship_address
 * @property string|null $dropship_customer_ref
 * @property int|null $dropship_sales_order_id
 * @property string $subtotal
 * @property string $vatable_amount
 * @property string $zero_rated_amount
 * @property string $exempt_amount
 * @property string $vat_amount
 * @property string $total
 * @property string $ewt_amount
 * @property string $net_payable
 * @property string|null $void_reason
 * @property CarbonInterface|null $submitted_at
 * @property int|null $submitted_by
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface|null $cancelled_at
 * @property int|null $cancelled_by
 * @property CarbonInterface|null $closed_at
 * @property int|null $closed_by
 * @property string|null $close_reason
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Supplier|null $supplier
 * @property-read Department|null $department
 * @property-read Location|null $shipTo
 * @property-read User|null $buyer
 * @property-read User|null $creator
 * @property-read User|null $canceller
 * @property-read User|null $closer
 * @property-read Collection<int, PurchaseOrderLine> $lines
 * @property-read Collection<int, PurchaseOrderRevision> $revisions
 * @property-read PurchaseOrderRevision|null $pendingRevision
 */
#[Fillable([
    'supplier_id', 'order_date', 'expected_date', 'department_id', 'ship_to_location_id', 'currency',
    'fx_rate', 'payment_terms_days', 'match_mode', 'notes',
    'is_dropship', 'dropship_customer_name', 'dropship_contact', 'dropship_phone', 'dropship_address', 'dropship_customer_ref',
])]
class PurchaseOrder extends Model implements Approvable, HasApprovalRequester
{
    protected $attributes = [
        'status' => 'draft',
        'revision' => 1,
        'currency' => 'PHP',
        'fx_rate' => '1',
        'prices_include_vat' => false,
    ];

    public function isDraft(): bool
    {
        return $this->status === PurchaseOrderStatus::Draft;
    }

    /** Sent or partly received: changes go through an amendment. */
    public function isAmendable(): bool
    {
        return in_array($this->status, [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived], true);
    }

    public function hasPendingAmendment(): bool
    {
        return $this->pending_revision !== null;
    }

    public function label(): string
    {
        $supplier = $this->supplier;

        return $supplier === null ? $this->number : "{$this->number} · {$supplier->name}";
    }

    public function approvalDocumentType(): ApprovalDocumentType
    {
        return ApprovalDocumentType::PurchaseOrder;
    }

    public function approvalDocumentId(): int
    {
        return $this->id;
    }

    /** The amendment's revision while one waits for approval, otherwise the current revision. */
    public function approvalRevision(): int
    {
        return $this->pending_revision ?? $this->revision;
    }

    /**
     * VAT-inclusive total in pesos (total × fx rate), so the approval bands apply whatever the
     * order's currency; for a pending amendment the NEW total from its snapshot.
     */
    public function approvalAmount(): string
    {
        $total = $this->total;
        $rate = $this->fx_rate;

        if ($this->pending_revision !== null) {
            $snapshot = $this->pendingRevision->snapshot ?? null;
            $total = is_string($snapshot['totals']['total'] ?? null) ? $snapshot['totals']['total'] : $total;
            $rate = is_string($snapshot['header']['fx_rate'] ?? null) ? $snapshot['header']['fx_rate'] : $rate;
        }

        return (string) BigDecimal::of($total)->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp);
    }

    public function approvalDepartmentId(): ?int
    {
        return $this->department_id;
    }

    /** Whoever raised the order (its creator, else its buyer), also while an amendment by someone else waits. */
    public function approvalRequesterId(): ?int
    {
        return $this->created_by ?? $this->buyer_id;
    }

    /**
     * The order's creator and submitter; while an amendment waits, its author comes first.
     *
     * @return list<int>
     */
    public function approvalBlockedUserIds(): array
    {
        $amendedBy = $this->pending_revision === null ? null : $this->pendingRevision?->created_by;

        return array_values(array_unique(array_filter(
            [$amendedBy, $this->created_by ?? $this->buyer_id, $this->submitted_by],
            fn (?int $id): bool => $id !== null,
        )));
    }

    public function approvalLabel(): string
    {
        $label = $this->label();

        return $this->pending_revision === null ? $label : "{$label} · Rev {$this->pending_revision}";
    }

    public function approvalUrl(): string
    {
        return route('purchasing.orders.show', $this);
    }

    public function onFullyApproved(User $approver): void
    {
        app(PurchaseOrderService::class)->applyApproval($this, $approver);
    }

    public function onRejected(User $approver, string $comment): void
    {
        app(PurchaseOrderService::class)->applyRejection($this, $approver, $comment);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function shipTo(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'ship_to_location_id');
    }

    /** @return BelongsTo<User, $this> */
    public function buyer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<User, $this> */
    public function closer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class)->orderBy('line_no');
    }

    /** @return HasMany<PurchaseOrderRevision, $this> */
    public function revisions(): HasMany
    {
        return $this->hasMany(PurchaseOrderRevision::class)->orderBy('revision');
    }

    /**
     * The amendment waiting for approval (at most one at a time).
     *
     * @return HasOne<PurchaseOrderRevision, $this>
     */
    public function pendingRevision(): HasOne
    {
        return $this->hasOne(PurchaseOrderRevision::class)->where('status', RevisionStatus::ForApproval);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'supplier_id' => 'integer',
            'revision' => 'integer',
            'pending_revision' => 'integer',
            'rfq_quote_id' => 'integer',
            'status' => PurchaseOrderStatus::class,
            'order_date' => 'date',
            'expected_date' => 'date',
            'department_id' => 'integer',
            'ship_to_location_id' => 'integer',
            'buyer_id' => 'integer',
            'fx_rate' => 'decimal:6',
            'prices_include_vat' => 'boolean',
            'is_dropship' => 'boolean',
            'payment_terms_days' => 'integer',
            'match_mode' => MatchMode::class,
            'subtotal' => 'decimal:4',
            'vatable_amount' => 'decimal:4',
            'zero_rated_amount' => 'decimal:4',
            'exempt_amount' => 'decimal:4',
            'vat_amount' => 'decimal:4',
            'total' => 'decimal:4',
            'ewt_amount' => 'decimal:4',
            'net_payable' => 'decimal:4',
            'submitted_at' => 'datetime',
            'submitted_by' => 'integer',
            'approved_at' => 'datetime',
            'sent_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancelled_by' => 'integer',
            'closed_at' => 'datetime',
            'closed_by' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
