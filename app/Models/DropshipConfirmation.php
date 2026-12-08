<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A supplier delivery straight to the customer on a drop-ship purchase order: who received it, the supplier's
 * delivery receipt and an optional proof-of-delivery photo (private disk). The posted Inventory DS document
 * (Supplier → Customer, Dr drop-ship clearing / Cr GRNI) carries the qty and cost.
 *
 * billed_* is set by "Mark billed" once the customer was invoiced; accounting then clears the cost to COGS by
 * a manual journal outside Purchasing.
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_order_id
 * @property int|null $stock_document_id
 * @property CarbonInterface $delivered_on
 * @property string $received_by_name
 * @property string $supplier_dr_no
 * @property string|null $attachment_path
 * @property string|null $idempotency_key
 * @property int|null $created_by
 * @property CarbonInterface|null $billed_at
 * @property int|null $billed_by
 * @property string|null $billed_reference
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseOrder|null $order
 * @property-read StockDocument|null $document
 * @property-read User|null $creator
 * @property-read User|null $biller
 */
#[Fillable(['delivered_on', 'received_by_name', 'supplier_dr_no'])]
class DropshipConfirmation extends Model
{
    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function biller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'billed_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'purchase_order_id' => 'integer',
            'stock_document_id' => 'integer',
            'delivered_on' => 'date',
            'created_by' => 'integer',
            'billed_at' => 'datetime',
            'billed_by' => 'integer',
        ];
    }
}
