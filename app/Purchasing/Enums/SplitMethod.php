<?php

namespace App\Purchasing\Enums;

enum SplitMethod: string
{
    case Weight = 'weight';
    case Value = 'value';
    case Qty = 'qty';
    case Volume = 'volume';

    public function label(): string
    {
        return match ($this) {
            self::Weight => 'Weight',
            self::Value => 'Value',
            self::Qty => 'Quantity',
            self::Volume => 'Volume',
        };
    }

    /** The landed_cost_lines column the split reads. */
    public function column(): string
    {
        return match ($this) {
            self::Weight => 'basis_weight',
            self::Value => 'basis_value',
            self::Qty => 'basis_qty',
            self::Volume => 'basis_volume',
        };
    }
}
