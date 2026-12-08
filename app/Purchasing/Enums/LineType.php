<?php

namespace App\Purchasing\Enums;

use App\Models\PurchasingSetting;

enum LineType: string
{
    case Stock = 'stock';
    case NonStock = 'non_stock';
    case Service = 'service';
    case Asset = 'asset';
    case Subcontract = 'subcontract';

    public function label(): string
    {
        return match ($this) {
            self::Stock => 'Stock',
            self::NonStock => 'Non-stock',
            self::Service => 'Service',
            self::Asset => 'Asset',
            self::Subcontract => 'Subcontract',
        };
    }

    /**
     * The types offered while the purchasing feature toggles are what they are: no stock lines with
     * stock lines off, no subcontract lines with subcontracting off.
     *
     * @return list<self>
     */
    public static function enabledUnder(PurchasingSetting $settings): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $type): bool => match ($type) {
                self::Stock => $settings->enabled(PurchasingFeature::StockLines),
                self::Subcontract => $settings->enabled(PurchasingFeature::Subcontracting),
                default => true,
            },
        ));
    }
}
