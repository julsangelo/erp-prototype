<?php

namespace App\Accounting\Enums;

enum AccountStatus: string
{
    case Active = 'active';
    case NeedsReview = 'needs_review';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::NeedsReview => 'Needs review',
            self::Archived => 'Archived',
        };
    }
}
