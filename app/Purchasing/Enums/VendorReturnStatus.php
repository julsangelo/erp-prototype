<?php

namespace App\Purchasing\Enums;

enum VendorReturnStatus: string
{
    case Draft = 'draft';
    case ForApproval = 'for_approval';
    case Approved = 'approved';
    case Shipped = 'shipped';
    case Settled = 'settled';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ForApproval => 'For approval',
            self::Approved => 'Approved',
            self::Shipped => 'Shipped back',
            self::Settled => 'Settled',
            self::Cancelled => 'Cancelled',
        };
    }

    public function isCancellable(): bool
    {
        return in_array($this, [self::Draft, self::ForApproval, self::Approved], true);
    }

    /**
     * Statuses whose qty still counts against what can be returned from a receipt line.
     *
     * @return list<self>
     */
    public static function counting(): array
    {
        return [self::Draft, self::ForApproval, self::Approved, self::Shipped, self::Settled];
    }
}
