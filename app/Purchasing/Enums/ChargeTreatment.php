<?php

namespace App\Purchasing\Enums;

enum ChargeTreatment: string
{
    case Cost = 'cost';
    case InputVat = 'input_vat';

    public function label(): string
    {
        return match ($this) {
            self::Cost => 'Cost',
            self::InputVat => 'Input VAT',
        };
    }
}
