<?php

namespace App\Purchasing\Enums;

enum DebitMemoStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Applied = 'applied';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Posted => 'Posted',
            self::Applied => 'Applied',
            self::Cancelled => 'Cancelled',
        };
    }
}
