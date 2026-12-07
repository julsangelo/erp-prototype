<?php

namespace App\Purchasing\Enums;

enum ReturnSettlement: string
{
    case DebitMemo = 'debit_memo';
    case Replacement = 'replacement';
    case Refund = 'refund';

    public function label(): string
    {
        return match ($this) {
            self::DebitMemo => 'Debit memo',
            self::Replacement => 'Replacement',
            self::Refund => 'Refund',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::DebitMemo => 'Deduct from the next payment',
            self::Replacement => 'Reopens the returned qty on the PO for a new receipt',
            self::Refund => 'Supplier pays back',
        };
    }
}
