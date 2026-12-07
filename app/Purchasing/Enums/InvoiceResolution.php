<?php

namespace App\Purchasing\Enums;

enum InvoiceResolution: string
{
    case AcceptDifference = 'accept_difference';
    case DebitMemo = 'debit_memo';
    case CreditMemoRequested = 'credit_memo_requested';

    public function label(): string
    {
        return match ($this) {
            self::AcceptDifference => 'Difference accepted',
            self::DebitMemo => 'Paid at PO price, debit memo for the rest',
            self::CreditMemoRequested => 'Credit memo requested from the supplier',
        };
    }
}
