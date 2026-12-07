<?php

namespace App\Inventory\Enums;

enum LocationType: string
{
    case Internal = 'internal';
    case Supplier = 'supplier';
    case Customer = 'customer';
    case Production = 'production';
    case Transit = 'transit';
    case Scrap = 'scrap';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return match ($this) {
            self::Internal => 'Internal',
            self::Supplier => 'Supplier',
            self::Customer => 'Customer',
            self::Production => 'Production / WIP',
            self::Transit => 'Transit',
            self::Scrap => 'Scrap',
            self::Adjustment => 'Inventory adjustment',
        };
    }

    /**
     * Stock in these locations is owned stock (counts towards on hand and value).
     */
    public function holdsStock(): bool
    {
        return $this === self::Internal || $this === self::Transit;
    }

    /** Code of the system (virtual) location of this type, e.g. V/SUP. */
    public function systemCode(): ?string
    {
        return match ($this) {
            self::Internal => null,
            self::Supplier => 'V/SUP',
            self::Customer => 'V/CUS',
            self::Production => 'V/PRD',
            self::Transit => 'V/TRN',
            self::Scrap => 'V/SCR',
            self::Adjustment => 'V/ADJ',
        };
    }
}
