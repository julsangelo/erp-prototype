<?php

namespace App\Inventory\Enums;

enum LotStatus: string
{
    case Quarantine = 'quarantine';
    case Released = 'released';
    case Rejected = 'rejected';
    case Blocked = 'blocked';

    public function label(): string
    {
        return match ($this) {
            self::Quarantine => 'Quarantine',
            self::Released => 'Released',
            self::Rejected => 'Rejected',
            self::Blocked => 'Blocked',
        };
    }
}
