<?php

namespace App\Models;

use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\VatType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $purchase_order_id
 * @property int|null $request_line_id
 * @property int|null $agreement_line_id
 * @property int $line_no
 * @property LineType $line_type
 * @property int|null $item_id
 * @property string $description
 * @property string|null $expense_account
 * @property string|null $asset_class
 * @property int|null $bom_id
 * @property int|null $production_order_id
 * @property string $scrap_qty
 * @property int|null $deliver_to_location_id
 * @property string $qty_ordered
 * @property string $qty_received
 * @property string $qty_invoiced
 * @property string $qty_returned
 * @property string $qty_returned_credit
 * @property int|null $uom_id
 * @property string|null $uom_label
 * @property string $unit_price
 * @property string $amount
 * @property VatType $vat_type
 * @property string $vat_amount
 * @property string|null $ewt_atc
 * @property string|null $ewt_rate
 * @property string $ewt_amount
 * @property CarbonInterface|null $expected_date
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseOrder|null $order
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 * @property-read Location|null $deliverTo
 * @property-read PurchaseRequestLine|null $requestLine
 * @property-read Bom|null $bom
 */
#[Fillable([
    'line_no', 'line_type', 'item_id', 'description', 'expense_account', 'asset_class', 'bom_id', 'deliver_to_location_id',
    'qty_ordered', 'uom_id', 'uom_label', 'unit_price', 'amount', 'vat_type', 'vat_amount', 'ewt_atc',
    'ewt_rate', 'ewt_amount', 'expected_date',
])]
class PurchaseOrderLine extends Model
{
    protected $attributes = [
        'qty_received' => '0',
        'qty_invoiced' => '0',
        'qty_returned' => '0',
        'qty_returned_credit' => '0',
        'scrap_qty' => '0',
    ];

    /**
     * Qty that can still be billed against: received minus what went back to the supplier under a debit
     * memo or refund (a replacement return already lowers qty_received itself).
     */
    public function netReceived(): BigDecimal
    {
        $net = BigDecimal::of($this->qty_received)->minus($this->qty_returned_credit);

        return $net->isNegative() ? BigDecimal::zero() : $net;
    }

    /** @return BelongsTo<PurchaseOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrder::class, 'purchase_order_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function deliverTo(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'deliver_to_location_id');
    }

    /** @return BelongsTo<Bom, $this> */
    public function bom(): BelongsTo
    {
        return $this->belongsTo(Bom::class);
    }

    /** @return BelongsTo<PurchaseRequestLine, $this> */
    public function requestLine(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequestLine::class, 'request_line_id');
    }

    /** @return BelongsTo<BlanketAgreementLine, $this> */
    public function agreementLine(): BelongsTo
    {
        return $this->belongsTo(BlanketAgreementLine::class, 'agreement_line_id');
    }

    /**
     * VAT-exclusive unit price in the order's currency (12 dp, unrounded): the single net price receiving
     * and invoicing both use. When the order's prices include VAT, a vatable line's stored amount is gross,
     * so the net price is (amount − VAT) ÷ qty; otherwise it is the unit price itself.
     */
    public function netUnitPrice(?bool $pricesIncludeVat = null): BigDecimal
    {
        $includesVat = $pricesIncludeVat ?? (bool) $this->order?->prices_include_vat;

        if ($includesVat && $this->vat_type === VatType::Vatable && BigDecimal::of($this->qty_ordered)->isPositive()) {
            return BigDecimal::of($this->amount)
                ->minus($this->vat_amount)
                ->dividedBy($this->qty_ordered, 12, RoundingMode::HalfUp);
        }

        return BigDecimal::of($this->unit_price)->toScale(12, RoundingMode::HalfUp);
    }

    /** Unit shown next to the quantity: the UoM symbol, else the free-text unit. */
    public function unitLabel(): string
    {
        return $this->uom->symbol ?? ($this->uom_label ?? '');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'purchase_order_id' => 'integer',
            'request_line_id' => 'integer',
            'agreement_line_id' => 'integer',
            'line_no' => 'integer',
            'line_type' => LineType::class,
            'item_id' => 'integer',
            'bom_id' => 'integer',
            'production_order_id' => 'integer',
            'scrap_qty' => 'decimal:4',
            'deliver_to_location_id' => 'integer',
            'qty_ordered' => 'decimal:4',
            'qty_received' => 'decimal:4',
            'qty_invoiced' => 'decimal:4',
            'qty_returned' => 'decimal:4',
            'qty_returned_credit' => 'decimal:4',
            'uom_id' => 'integer',
            'unit_price' => 'decimal:6',
            'amount' => 'decimal:4',
            'vat_type' => VatType::class,
            'vat_amount' => 'decimal:4',
            'ewt_rate' => 'decimal:4',
            'ewt_amount' => 'decimal:4',
            'expected_date' => 'date',
        ];
    }
}
