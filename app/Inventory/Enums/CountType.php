<?php

namespace App\Inventory\Enums;

enum CountType: string
{
    case Full = 'full';
    case Cycle = 'cycle';

    public function label(): string
    {
        return match ($this) {
            self::Full => 'Full count',
            self::Cycle => 'Cycle count',
        };
    }
}
