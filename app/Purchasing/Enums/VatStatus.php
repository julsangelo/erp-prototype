<?php

namespace App\Purchasing\Enums;

enum VatStatus: string
{
    case Vat = 'vat';
    case NonVat = 'non_vat';

    public function label(): string
    {
        return match ($this) {
            self::Vat => 'VAT registered',
            self::NonVat => 'Non-VAT',
        };
    }
}
