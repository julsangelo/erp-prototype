<?php

namespace App\Accounting\Enums;

/** OBJ- GL opening balances (phase 2); JV- manual journals (phase 3). */
enum ManualJournalKind: string
{
    case Opening = 'opening';
    case Manual = 'manual';

    public function prefix(): string
    {
        return match ($this) {
            self::Opening => 'OBJ',
            self::Manual => 'JV',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Opening => 'GL opening balances',
            self::Manual => 'Manual journal',
        };
    }
}
