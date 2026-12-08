<?php

namespace App\Purchasing\Enums;

enum VatType: string
{
    case Vatable = 'vatable';
    case ZeroRated = 'zero_rated';
    case Exempt = 'exempt';

    public function label(): string
    {
        return match ($this) {
            self::Vatable => 'Vatable',
            self::ZeroRated => 'Zero-rated',
            self::Exempt => 'Exempt',
        };
    }
}
