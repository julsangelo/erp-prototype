<?php

namespace App\Purchasing\Enums;

/**
 * Status of a purchase order revision. Revision 1 is written when the order is first
 * approved; an amendment starts as for_approval and ends approved or rejected.
 */
enum RevisionStatus: string
{
    case Draft = 'draft';
    case ForApproval = 'for_approval';
    case Approved = 'approved';
    case Rejected = 'rejected';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::ForApproval => 'For approval',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
        };
    }
}
