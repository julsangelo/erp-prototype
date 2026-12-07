<?php

namespace App\Inventory\Planning;

enum LotSizing: string
{
    case LotForLot = 'lot_for_lot';
    case Fixed = 'fixed';
    case MoqMultiple = 'moq_multiple';

    public function label(): string
    {
        return match ($this) {
            self::LotForLot => 'Lot for lot',
            self::Fixed => 'Fixed batch',
            self::MoqMultiple => 'MOQ plus multiple',
        };
    }
}
