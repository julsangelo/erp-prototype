<?php

namespace App\Inventory\Enums;

enum DocumentStatus: string
{
    case Draft = 'draft';
    case ForApproval = 'for_approval';
    case InTransit = 'in_transit';
    case Posted = 'posted';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ForApproval => 'For approval',
            self::InTransit => 'In transit',
            self::Posted => 'Posted',
            self::Cancelled => 'Cancelled',
        };
    }
}
