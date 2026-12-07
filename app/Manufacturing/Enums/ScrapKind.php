<?php

namespace App\Manufacturing\Enums;

/** Normal scrap stays in the product cost; abnormal scrap is expensed (Dr Inventory loss / Cr WIP). */
enum ScrapKind: string
{
    case Normal = 'normal';
    case Abnormal = 'abnormal';

    public function label(): string
    {
        return match ($this) {
            self::Normal => 'Normal',
            self::Abnormal => 'Abnormal',
        };
    }
}
