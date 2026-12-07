<?php

namespace App\Inventory\Enums;

enum CountStatus: string
{
    case Draft = 'draft';
    case Counting = 'counting';
    case ForApproval = 'for_approval';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Counting => 'Counting',
            self::ForApproval => 'For approval',
            self::Posted => 'Posted',
            self::Cancelled => 'Cancelled',
        };
    }
}
