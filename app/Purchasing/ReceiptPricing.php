<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\Uom;
use App\Purchasing\Enums\VatType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What a received qty is worth at the purchase order price: VAT-exclusive, times the order's fx rate, so
 * always in pesos. The price comes from the line's stored figures (amount and VAT computed when the order or
 * its amendment was saved), so a later change of the "prices include VAT" setting cannot change receipt cost.
 */
class ReceiptPricing
{
    private const int WORKING_SCALE = 12;

    public function __construct(private readonly UomConverter $converter) {}

    /** Net unit price in pesos per purchase order line unit, unrounded (12 dp). */
    public function netUnitPrice(PurchaseOrder $order, PurchaseOrderLine $line): BigDecimal
    {
        $price = BigDecimal::of($line->unit_price);

        if ($this->amountIncludesVat($line) && BigDecimal::of($line->qty_ordered)->isPositive()) {
            $price = BigDecimal::of($line->amount)
                ->minus($line->vat_amount)
                ->dividedBy($line->qty_ordered, self::WORKING_SCALE, RoundingMode::HalfUp);
        }

        return $price->multipliedBy($order->fx_rate)->toScale(self::WORKING_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Whether the stored amount is VAT-inclusive. Exclusive lines carry VAT = amount × 12% (rounded to 4 dp);
     * inclusive ones carry amount − amount ÷ 1.12 (about 10.7%), so the stored pair tells them apart.
     */
    public function amountIncludesVat(PurchaseOrderLine $line): bool
    {
        if ($line->vat_type !== VatType::Vatable) {
            return false;
        }

        $exclusiveVat = BigDecimal::of($line->amount)
            ->multipliedBy(PurchaseOrderCalculator::VAT_RATE)
            ->toScale(4, RoundingMode::HalfUp);

        return ! $exclusiveVat->isEqualTo($line->vat_amount);
    }

    /**
     * Receipt line unit cost (6 dp) for a stock line received in $uom, which may differ from the order's unit.
     *
     * @throws UomConversionException when $uom cannot be converted for the item
     */
    public function unitCostIn(PurchaseOrder $order, PurchaseOrderLine $line, Item $item, Uom $uom): string
    {
        $price = $this->netUnitPrice($order, $line);

        if ($line->uom_id !== null && $line->uom_id !== $uom->id) {
            $orderUom = Uom::query()->findOrFail($line->uom_id);
            $price = $price
                ->multipliedBy($this->converter->factor($item, $uom))
                ->dividedBy($this->converter->factor($item, $orderUom), self::WORKING_SCALE, RoundingMode::HalfUp);
        }

        return (string) $price->toScale(6, RoundingMode::HalfUp);
    }

    /** Value (4 dp) of a qty in the purchase order line's unit. */
    public function value(PurchaseOrder $order, PurchaseOrderLine $line, BigDecimal|string $qty): string
    {
        return (string) BigDecimal::of($qty)
            ->multipliedBy($this->netUnitPrice($order, $line))
            ->toScale(4, RoundingMode::HalfUp);
    }
}
