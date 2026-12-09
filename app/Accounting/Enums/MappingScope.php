<?php

namespace App\Accounting\Enums;

enum MappingScope: string
{
    case Company = 'company';
    case ItemCategory = 'item_category';
    case ReasonCode = 'reason_code';
    case Warehouse = 'warehouse';

    public function label(): string
    {
        return match ($this) {
            self::Company => 'Company default',
            self::ItemCategory => 'Item category',
            self::ReasonCode => 'Reason code',
            self::Warehouse => 'Warehouse',
        };
    }
}
