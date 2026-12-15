<?php

namespace App\Accounting\Enums;

enum NormalBalance: string
{
    case Debit = 'debit';
    case Credit = 'credit';

    public function short(): string
    {
        return $this === self::Debit ? 'Dr' : 'Cr';
    }
}
