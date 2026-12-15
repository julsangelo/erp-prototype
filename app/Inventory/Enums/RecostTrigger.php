<?php

namespace App\Inventory\Enums;

/**
 * Jobs can be created manually or queued after a back-dated stock posting.
 */
enum RecostTrigger: string
{
    case Backdate = 'backdate';
    case Manual = 'manual';

    public function label(): string
    {
        return match ($this) {
            self::Backdate => 'Back-dated posting',
            self::Manual => 'Manual',
        };
    }
}
