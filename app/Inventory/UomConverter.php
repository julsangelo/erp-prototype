<?php

namespace App\Inventory;

use App\Inventory\Exceptions\UomConversionException;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\Uom;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

class UomConverter
{
    /**
     * Convert a quantity in $uom to the item's base unit, rounded HALF_UP to the base unit's precision.
     * Returns a decimal string with 4 places.
     *
     * @throws UomConversionException when the units measure different things or the result rounds to zero
     */
    public function toBase(Item $item, Uom $uom, string $qty): string
    {
        $base = $this->baseUom($item);
        $precision = max(0, min(4, $base->rounding_precision));
        $exact = BigDecimal::of($qty)->multipliedBy($this->factor($item, $uom));
        $result = $exact->toScale($precision, RoundingMode::HalfUp);

        if ($result->isNegativeOrZero()) {
            throw new UomConversionException("Quantity is too small for {$uom->symbol}.", 'qty');
        }

        // Rounding is for conversion noise (15 × 0.33333333), not for silently changing what was counted:
        // 2.4 pcs would post 2 pcs while the line (and a receipt's value) says 2.4.
        $places = $precision === 0 ? 'whole numbers' : "at most {$precision} decimals";

        if ($uom->id === $base->id && ! $exact->isEqualTo($result)) {
            throw new UomConversionException("Quantities in {$base->symbol} take {$places}.", 'qty');
        }

        if ($precision === 0 && $exact->minus($result)->abs()->isGreaterThan('0.0001')) {
            throw new UomConversionException(
                "{$qty} {$uom->symbol} is ".$exact->strippedOfTrailingZeros()." {$base->symbol}; {$base->symbol} take whole numbers.",
                'qty',
            );
        }

        return (string) $result->toScale(4);
    }

    /**
     * How many base units one $uom is for this item: an item conversion first, else the ratio within the category.
     */
    public function factor(Item $item, Uom $uom): BigDecimal
    {
        $base = $this->baseUom($item);

        if ($uom->id === $base->id) {
            return BigDecimal::one();
        }

        return $this->factorWith($item, $uom, ItemUomConversion::query()
            ->where('item_id', $item->id)
            ->where('uom_id', $uom->id)
            ->value('factor_to_base'));
    }

    /**
     * Same as factor(), but the item's own conversion (factor_to_base, or null when it has none for this unit)
     * is supplied by the caller, so a batch can load conversions in one query.
     */
    public function factorWith(Item $item, Uom $uom, mixed $conversion): BigDecimal
    {
        $base = $this->baseUom($item);

        if ($uom->id === $base->id) {
            return BigDecimal::one();
        }

        if ($conversion !== null) {
            return BigDecimal::of((string) $conversion);
        }

        if ($uom->category_id !== $base->category_id) {
            throw new UomConversionException(
                "{$uom->symbol} cannot be converted to {$base->symbol}: they measure different things. Add an item conversion first.",
                'uom_id',
            );
        }

        return BigDecimal::of($uom->ratio)->dividedBy($base->ratio, 12, RoundingMode::HalfUp);
    }

    private function baseUom(Item $item): Uom
    {
        return $item->baseUom ?? Uom::query()->findOrFail($item->base_uom_id);
    }
}
