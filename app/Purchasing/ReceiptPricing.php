<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockDocumentLine;
use App\Models\Uom;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What a received qty is worth at the purchase order price: VAT-exclusive, times the order's fx rate, so
 * always in pesos. The net price comes from PurchaseOrderLine::netUnitPrice(), driven by the order's
 * prices_include_vat snapshot, so a later change of the setting cannot change receipt cost.
 */
class ReceiptPricing
{
    private const int WORKING_SCALE = 12;

    public function __construct(private readonly UomConverter $converter) {}

    /** Net unit price in pesos per purchase order line unit, unrounded (12 dp): the line's net price × fx rate. */
    public function netUnitPrice(PurchaseOrder $order, PurchaseOrderLine $line): BigDecimal
    {
        return $line->netUnitPrice($order->prices_include_vat)
            ->multipliedBy($order->fx_rate)
            ->toScale(self::WORKING_SCALE, RoundingMode::HalfUp);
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

    /**
     * The receipt line's qty in the purchase order line's unit (4 dp), via the base qty when the units differ.
     */
    public function qtyInOrderUnit(StockDocumentLine $line, PurchaseOrderLine $orderLine): BigDecimal
    {
        if ($orderLine->uom_id === null || $orderLine->uom_id === $line->uom_id) {
            return BigDecimal::of($line->qty);
        }

        $item = Item::query()->with('baseUom')->findOrFail($line->item_id);
        $factor = $this->converter->factor($item, Uom::query()->findOrFail($orderLine->uom_id));

        return BigDecimal::of($line->qty_base)->dividedBy($factor, 4, RoundingMode::HalfUp);
    }

    /** Value (4 dp) of a qty in the purchase order line's unit. */
    public function value(PurchaseOrder $order, PurchaseOrderLine $line, BigDecimal|string $qty): string
    {
        return (string) BigDecimal::of($qty)
            ->multipliedBy($this->netUnitPrice($order, $line))
            ->toScale(4, RoundingMode::HalfUp);
    }
}
