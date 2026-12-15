<?php

namespace App\Inventory\Enums;

/**
 * RC-1 reaches queued, preview, failed and cancelled; posted comes with RC-2.
 */
enum RecostStatus: string
{
    case Queued = 'queued';
    case Preview = 'preview';
    case Posted = 'posted';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Preview => 'Preview',
            self::Posted => 'Posted',
            self::Failed => 'Failed',
            self::Cancelled => 'Cancelled',
        };
    }

    /** The job still holds its items (one open job per item) and can be refreshed or discarded. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Queued, self::Preview, self::Failed], true);
    }
}
