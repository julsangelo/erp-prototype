<?php

namespace App\Manufacturing\Enums;

/** Manual = issued by hand before output; backflush = consumed automatically when output is posted. */
enum Consumption: string
{
    case Manual = 'manual';
    case Backflush = 'backflush';

    public function label(): string
    {
        return match ($this) {
            self::Manual => 'Manual issue',
            self::Backflush => 'Backflush',
        };
    }
}
