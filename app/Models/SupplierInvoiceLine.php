<?php

namespace App\Models;

use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\VatType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $supplier_invoice_id
 * @property int $line_no
 * @property int $purchase_order_line_id
 * @property string $qty
 * @property string $unit_price
 * @property string $amount
 * @property string $net_amount
 * @property VatType $vat_type
 * @property string $vat_amount
 * @property string|null $ewt_atc
 * @property string|null $ewt_rate
 * @property string $ewt_amount
 * @property string $variance_amount
 * @property MatchStatus|null $match_status
 * @property string|null $billed_qty
 * @property string|null $billed_unit_price
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read SupplierInvoice|null $invoice
 * @property-read PurchaseOrderLine|null $orderLine
 */
#[Fillable([
    'line_no', 'purchase_order_line_id', 'qty', 'unit_price', 'amount', 'net_amount', 'vat_type', 'vat_amount',
    'ewt_atc', 'ewt_rate', 'ewt_amount', 'variance_amount', 'match_status',
])]
class SupplierInvoiceLine extends Model
{
    protected $attributes = [
        'variance_amount' => '0',
    ];

    /** @return BelongsTo<SupplierInvoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(SupplierInvoice::class, 'supplier_invoice_id');
    }

    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function orderLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'supplier_invoice_id' => 'integer',
            'line_no' => 'integer',
            'purchase_order_line_id' => 'integer',
            'qty' => 'decimal:4',
            'unit_price' => 'decimal:6',
            'amount' => 'decimal:4',
            'net_amount' => 'decimal:4',
            'vat_type' => VatType::class,
            'vat_amount' => 'decimal:4',
            'ewt_rate' => 'decimal:4',
            'ewt_amount' => 'decimal:4',
            'variance_amount' => 'decimal:4',
            'match_status' => MatchStatus::class,
            'billed_qty' => 'decimal:4',
            'billed_unit_price' => 'decimal:6',
        ];
    }
}
