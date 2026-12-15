<?php

namespace App\Inventory\Enums;

/**
 * Manual runs only in RC-1; back-dated postings queue jobs from RC-3.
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
