<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $vendor_return_id
 * @property int $purchase_order_line_id
 * @property int $stock_document_line_id
 * @property int $item_id
 * @property int|null $lot_id
 * @property int $from_location_id
 * @property string $qty
 * @property string $qty_reopened replacement returns: qty reopened on the PO line (order unit)
 * @property string $qty_replaced replacement returns: how much of it receipts have replaced
 * @property int $uom_id
 * @property string $unit_cost
 * @property int|null $reason_code_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read VendorReturn|null $vendorReturn
 * @property-read PurchaseOrderLine|null $orderLine
 * @property-read StockDocumentLine|null $receiptLine
 * @property-read Item|null $item
 * @property-read Lot|null $lot
 * @property-read Location|null $fromLocation
 * @property-read Uom|null $uom
 * @property-read ReasonCode|null $reasonCode
 */
class VendorReturnLine extends Model
{
    /** @return BelongsTo<VendorReturn, $this> */
    public function vendorReturn(): BelongsTo
    {
        return $this->belongsTo(VendorReturn::class);
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    /** @return BelongsTo<StockDocumentLine, $this> */
    public function receiptLine(): BelongsTo
    {
        return $this->belongsTo(StockDocumentLine::class, 'stock_document_line_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return BelongsTo<ReasonCode, $this> */
    public function reasonCode(): BelongsTo
    {
        return $this->belongsTo(ReasonCode::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'vendor_return_id' => 'integer',
            'purchase_order_line_id' => 'integer',
            'stock_document_line_id' => 'integer',
            'item_id' => 'integer',
            'lot_id' => 'integer',
            'from_location_id' => 'integer',
            'qty' => 'decimal:4',
            'qty_reopened' => 'decimal:4',
            'qty_replaced' => 'decimal:4',
            'uom_id' => 'integer',
            'unit_cost' => 'decimal:6',
            'reason_code_id' => 'integer',
        ];
    }
}
