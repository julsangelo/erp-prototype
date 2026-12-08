<?php

namespace App\Inventory\Planning;

enum PlannedOrderType: string
{
    case Make = 'make';
    case Buy = 'buy';

    public function label(): string
    {
        return match ($this) {
            self::Make => 'Make',
            self::Buy => 'Buy',
        };
    }
}
