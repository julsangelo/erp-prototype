<?php

namespace App\Purchasing\Enums;

enum PurchaseOrderStatus: string
{
    case Draft = 'draft';
    case ForApproval = 'for_approval';
    case Approved = 'approved';
    case Sent = 'sent';
    case PartiallyReceived = 'partially_received';
    case Received = 'received';
    case Billed = 'billed';
    case Closed = 'closed';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ForApproval => 'For approval',
            self::Approved => 'Approved',
            self::Sent => 'Sent',
            self::PartiallyReceived => 'Partially received',
            self::Received => 'Received',
            self::Billed => 'Billed',
            self::Closed => 'Closed',
            self::Cancelled => 'Cancelled',
        };
    }
}
