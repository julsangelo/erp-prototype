<?php

namespace App\Purchasing\Enums;

enum RfqStatus: string
{
    case Draft = 'draft';
    case Sent = 'sent';
    case Closed = 'closed';
    case Awarded = 'awarded';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sent => 'Sent',
            self::Closed => 'Closed',
            self::Awarded => 'Awarded',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isCancellable(): bool
    {
        return in_array($this, [self::Draft, self::Sent, self::Closed], true);
    }
}
