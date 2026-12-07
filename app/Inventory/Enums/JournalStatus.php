<?php

namespace App\Inventory\Enums;

/**
 * pending → posted (GL module) or pending → exported (CSV batch). Posted and exported are final.
 */
enum JournalStatus: string
{
    case Pending = 'pending';
    case Posted = 'posted';
    case Exported = 'exported';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Posted => 'Posted',
            self::Exported => 'Exported',
        };
    }

    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }
}
