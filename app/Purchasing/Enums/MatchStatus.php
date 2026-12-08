<?php

namespace App\Purchasing\Enums;

/**
 * Result of matching one invoice line; the failing values double as the invoice's exception type.
 */
enum MatchStatus: string
{
    case Ok = 'ok';
    case Price = 'price';
    case Qty = 'qty';
    case NoReceipt = 'no_receipt';

    public function label(): string
    {
        return match ($this) {
            self::Ok => 'OK',
            self::Price => 'Price',
            self::Qty => 'Quantity',
            self::NoReceipt => 'No receipt',
        };
    }

    /** Higher wins when an invoice has several kinds of exception: no receipt > qty > price. */
    public function priority(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Price => 1,
            self::Qty => 2,
            self::NoReceipt => 3,
        };
    }

    /** Exceptions a person may settle with "accept the difference" or a debit memo. */
    public function isResolvable(): bool
    {
        return $this === self::Price || $this === self::Qty;
    }
}
