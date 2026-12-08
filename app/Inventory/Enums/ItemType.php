<?php

namespace App\Inventory\Enums;

enum ItemType: string
{
    case Stockable = 'stockable';
    case Consumable = 'consumable';
    case Service = 'service';

    public function label(): string
    {
        return match ($this) {
            self::Stockable => 'Stockable',
            self::Consumable => 'Consumable',
            self::Service => 'Service',
        };
    }
}
