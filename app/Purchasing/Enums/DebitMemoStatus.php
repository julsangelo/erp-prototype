<?php

namespace App\Purchasing\Enums;

enum DebitMemoStatus: string
{
    case Draft = 'draft';
    case Posted = 'posted';
    case Applied = 'applied';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Posted => 'Posted',
            self::Applied => 'Applied',
        };
    }
}
