<?php

namespace App\Inventory\Enums;

enum ItemClass: string
{
    case RawMaterial = 'raw_material';
    case Packaging = 'packaging';
    case SemiFinished = 'semi_finished';
    case FinishedGood = 'finished_good';
    case ByProduct = 'by_product';
    case SparePart = 'spare_part';
    case Merchandise = 'merchandise';

    public function label(): string
    {
        return match ($this) {
            self::RawMaterial => 'Raw material',
            self::Packaging => 'Packaging',
            self::SemiFinished => 'Semi-finished',
            self::FinishedGood => 'Finished good',
            self::ByProduct => 'By-product',
            self::SparePart => 'Spare part',
            self::Merchandise => 'Merchandise',
        };
    }
}
