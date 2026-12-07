<?php

namespace App\Inventory\Enums;

/**
 * Master data is never hard-deleted: it is archived instead.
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
