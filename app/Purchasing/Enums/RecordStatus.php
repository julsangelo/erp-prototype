<?php

namespace App\Purchasing\Enums;

/**
 * Master data is archived, never deleted.
 */
enum RecordStatus: string
{
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Archived => 'Archived',
        };
    }
}
