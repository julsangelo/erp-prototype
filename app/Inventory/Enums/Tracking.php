<?php

namespace App\Inventory\Enums;

enum Tracking: string
{
    case None = 'none';
    case Lot = 'lot';
    case Serial = 'serial';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None',
            self::Lot => 'Lot / batch',
            self::Serial => 'Serial number',
        };
    }
}
