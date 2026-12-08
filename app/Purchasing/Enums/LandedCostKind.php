<?php

namespace App\Purchasing\Enums;

enum LandedCostKind: string
{
    case Import = 'import';
    case Local = 'local';

    public function label(): string
    {
        return match ($this) {
            self::Import => 'Import shipment',
            self::Local => 'Landed cost',
        };
    }

    /** Document number prefix. */
    public function prefix(): string
    {
        return match ($this) {
            self::Import => 'SHP',
            self::Local => 'LC',
        };
    }
}
