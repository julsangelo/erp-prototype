<?php

namespace App\Models;

use App\Purchasing\Enums\RevisionStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * An approved (or proposed) state of a purchase order. snapshot = {header, lines, totals}
 * as built by PurchaseOrderService::snapshot(). Once approved a revision is a permanent
 * record: updating or deleting it throws.
 *
 * @property int $id
 * @property int $purchase_order_id
 * @property int $revision
 * @property RevisionStatus $status
 * @property array{header: array<string, mixed>, lines: list<array<string, mixed>>, totals: array<string, string>} $snapshot
 * @property string|null $change_note
 * @property int|null $created_by
 * @property int|null $approved_by
 * @property CarbonInterface|null $approved_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseOrder|null $order
 * @property-read User|null $creator
 * @property-read User|null $approver
 */
#[Fillable(['revision', 'status', 'snapshot', 'change_note'])]
class PurchaseOrderRevision extends Model
{
    protected static function booted(): void
    {
        static::updating(function (PurchaseOrderRevision $revision): void {
            $revision->guardApproved('changed');
        });

        static::deleting(function (PurchaseOrderRevision $revision): void {
            $revision->guardApproved('deleted');
        });
    }

    /** Status as last stored, before any unsaved change. */
    public function wasApproved(): bool
    {
        $status = $this->getRawOriginal('status');

        return $status === RevisionStatus::Approved->value;
    }

    private function guardApproved(string $action): void
    {
        if ($this->wasApproved()) {
            throw new LogicException("Approved revision {$this->revision} of purchase order {$this->purchase_order_id} cannot be {$action}.");
        }
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'purchase_order_id' => 'integer',
            'revision' => 'integer',
            'status' => RevisionStatus::class,
            'snapshot' => 'array',
            'created_by' => 'integer',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
        ];
    }
}
