<?php

namespace App\Purchasing\Enums;

enum PurchaseRequestSource: string
{
    case Replenishment = 'replenishment';
    case Planning = 'planning';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Replenishment => 'Replenishment',
            self::Planning => 'Material planning',
            self::Manual => 'Manual',
        };
    }
}
