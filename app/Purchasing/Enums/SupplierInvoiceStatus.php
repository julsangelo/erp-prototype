<?php

namespace App\Purchasing\Enums;

enum SupplierInvoiceStatus: string
{
    case Draft = 'draft';
    case Matched = 'matched';
    case Exception = 'exception';
    case OnHold = 'on_hold';
    case Posted = 'posted';
    case Voided = 'voided';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Matched => 'Matched',
            self::Exception => 'Exception',
            self::OnHold => 'On hold',
            self::Posted => 'Posted',
            self::Voided => 'Voided',
        };
    }

    /** Not posted and not voided: lines and decisions may still change. */
    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Matched, self::Exception, self::OnHold], true);
    }

    /** Waiting for a person on the matching exceptions screen. */
    public function needsDecision(): bool
    {
        return in_array($this, [self::Exception, self::OnHold], true);
    }
}
