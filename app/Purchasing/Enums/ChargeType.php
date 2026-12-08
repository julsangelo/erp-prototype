<?php

namespace App\Purchasing\Enums;

enum ChargeType: string
{
    case Freight = 'freight';
    case Insurance = 'insurance';
    case Duty = 'duty';
    case Brokerage = 'brokerage';
    case Port = 'port';
    case Arrastre = 'arrastre';
    case Trucking = 'trucking';
    case ImportVat = 'import_vat';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Freight => 'Freight',
            self::Insurance => 'Insurance',
            self::Duty => 'Customs duty',
            self::Brokerage => 'Brokerage',
            self::Port => 'Port and handling',
            self::Arrastre => 'Arrastre and wharfage',
            self::Trucking => 'Trucking',
            self::ImportVat => 'VAT on importation',
            self::Other => 'Other',
        };
    }
}
