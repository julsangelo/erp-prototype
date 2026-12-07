<?php

namespace App\Purchasing\Enums;

enum LineType: string
{
    case Stock = 'stock';
    case NonStock = 'non_stock';
    case Service = 'service';
    case Asset = 'asset';

    public function label(): string
    {
        return match ($this) {
            self::Stock => 'Stock',
            self::NonStock => 'Non-stock',
            self::Service => 'Service',
            self::Asset => 'Asset',
        };
    }
}
