<?php

namespace App\Purchasing;

use Brick\Math\BigDecimal;

final class Decimal
{
    /**
     * A stored decimal without trailing zeros for display and form fields, e.g. "2.0000" → "2".
     */
    public static function trim(?string $value): ?string
    {
        return $value === null ? null : (string) BigDecimal::of($value)->strippedOfTrailingZeros();
    }
}
