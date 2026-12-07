<?php

namespace App\Inventory;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\RoundingMode;

/**
 * Display formatting for decimal strings without going through floats.
 */
class Format
{
    /** Group thousands and round HALF_UP to $decimals places: 12345.5 → "12,345.50". */
    public static function number(BigNumber|string|null $value, int $decimals): string
    {
        $decimal = BigDecimal::of($value ?? '0')->toScale(max(0, $decimals), RoundingMode::HalfUp);
        $negative = $decimal->isNegative();
        $plain = (string) $decimal->abs();
        [$whole, $fraction] = array_pad(explode('.', $plain, 2), 2, '');
        $grouped = strrev(implode(',', str_split(strrev($whole), 3)));

        return ($negative ? '-' : '').$grouped.($fraction === '' ? '' : '.'.$fraction);
    }

    /** Quantity with the unit's rounding precision (0–4). */
    public static function qty(BigNumber|string|null $value, int $precision = 4): string
    {
        return self::number($value, max(0, min(4, $precision)));
    }

    /** Signed quantity for ledgers: "+12.5" / "−3". */
    public static function signedQty(BigNumber|string $value, int $precision, bool $outbound): string
    {
        return ($outbound ? '−' : '+').self::qty($value, $precision);
    }

    /** Money amount with 2 decimals, no currency symbol. */
    public static function money(BigNumber|string|null $value): string
    {
        return self::number($value, 2);
    }

    /** Unit cost with 4 decimals. */
    public static function cost(BigNumber|string|null $value): string
    {
        return self::number($value, 4);
    }

    /** Raw decimal string without trailing zeros, for form fields: "10.5000" → "10.5". */
    public static function raw(BigNumber|string|null $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return (string) BigDecimal::of($value)->strippedOfTrailingZeros();
    }
}
