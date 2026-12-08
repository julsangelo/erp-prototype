<?php

namespace App\Purchasing\Enums;

enum PurchaseRequestStatus: string
{
    case Draft = 'draft';
    case ForApproval = 'for_approval';
    case Approved = 'approved';
    case Converted = 'converted';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ForApproval => 'For approval',
            self::Approved => 'Approved',
            self::Converted => 'Converted',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }
}
