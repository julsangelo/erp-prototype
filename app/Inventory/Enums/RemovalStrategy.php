<?php

namespace App\Inventory\Enums;

enum RemovalStrategy: string
{
    case Fifo = 'fifo';
    case Fefo = 'fefo';

    public function label(): string
    {
        return match ($this) {
            self::Fifo => 'FIFO (first in, first out)',
            self::Fefo => 'FEFO (first expiry, first out)',
        };
    }
}
