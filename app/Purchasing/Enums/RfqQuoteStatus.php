<?php

namespace App\Purchasing\Enums;

enum RfqQuoteStatus: string
{
    case Invited = 'invited';
    case Replied = 'replied';
    case Declined = 'declined';
    case Awarded = 'awarded';
    case Lost = 'lost';

    public function label(): string
    {
        return match ($this) {
            self::Invited => 'Waiting for reply',
            self::Replied => 'Replied',
            self::Declined => 'Declined',
            self::Awarded => 'Awarded',
            self::Lost => 'Not awarded',
        };
    }
}
