<?php

namespace App\Manufacturing\Enums;

enum ProductionOrderStatus: string
{
    case Draft = 'draft';
    case Released = 'released';
    case InProgress = 'in_progress';
    case Completed = 'completed';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Released => 'Released',
            self::InProgress => 'In progress',
            self::Completed => 'Completed',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** Material can be issued, output posted, hours booked and material returned. */
    public function isRunning(): bool
    {
        return in_array($this, [self::Released, self::InProgress, self::Completed], true);
    }

    /** @return list<self> statuses counted as open work */
    public static function open(): array
    {
        return [self::Draft, self::Released, self::InProgress, self::Completed];
    }
}
