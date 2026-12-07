<?php

namespace App\Inventory\Enums;

enum ReasonAffects: string
{
    case Adjustment = 'adjustment';
    case Scrap = 'scrap';
    case Return = 'return';

    public function label(): string
    {
        return match ($this) {
            self::Adjustment => 'Adjustment',
            self::Scrap => 'Scrap',
            self::Return => 'Returns',
        };
    }
}
