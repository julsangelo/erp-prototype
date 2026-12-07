<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\Uom;
use App\Purchasing\Enums\VatType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * What a received qty is worth at the purchase order price: VAT-exclusive (net of VAT when the order's
 * prices include VAT), times the order's fx rate, so always in pesos.
 */
class ReceiptPricing
{
    private const int WORKING_SCALE = 12;

    public function __construct(private readonly UomConverter $converter) {}

    /** Net unit price in pesos per purchase order line unit, unrounded (12 dp). */
    public function netUnitPrice(PurchaseOrder $order, PurchaseOrderLine $line, PurchasingSetting $settings): BigDecimal
    {
        $price = BigDecimal::of($line->unit_price);

        if ($settings->prices_include_vat && $line->vat_type === VatType::Vatable) {
            $price = $price->dividedBy(BigDecimal::of(PurchaseOrderCalculator::VAT_RATE)->plus(1), self::WORKING_SCALE, RoundingMode::HalfUp);
        }

        return $price->multipliedBy($order->fx_rate)->toScale(self::WORKING_SCALE, RoundingMode::HalfUp);
    }

    /**
     * Receipt line unit cost (6 dp) for a stock line received in $uom, which may differ from the order's unit.
     *
     * @throws UomConversionException when $uom cannot be converted for the item
     */
    public function unitCostIn(PurchaseOrder $order, PurchaseOrderLine $line, Item $item, Uom $uom, PurchasingSetting $settings): string
    {
        $price = $this->netUnitPrice($order, $line, $settings);

        if ($line->uom_id !== null && $line->uom_id !== $uom->id) {
            $orderUom = Uom::query()->findOrFail($line->uom_id);
            $price = $price
                ->multipliedBy($this->converter->factor($item, $uom))
                ->dividedBy($this->converter->factor($item, $orderUom), self::WORKING_SCALE, RoundingMode::HalfUp);
        }

        return (string) $price->toScale(6, RoundingMode::HalfUp);
    }

    /** Value (4 dp) of a qty in the purchase order line's unit. */
    public function value(PurchaseOrder $order, PurchaseOrderLine $line, BigDecimal|string $qty, PurchasingSetting $settings): string
    {
        return (string) BigDecimal::of($qty)
            ->multipliedBy($this->netUnitPrice($order, $line, $settings))
            ->toScale(4, RoundingMode::HalfUp);
    }
}
