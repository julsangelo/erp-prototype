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
    /** Stock we own that sits at a subcontractor (one location per supplier, see SubcontractorLocations). */
    case Subcontractor = 'subcontractor';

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
            self::Subcontractor => 'At subcontractor',
        };
    }

    /**
     * Stock in these locations is owned stock (counts towards on hand and value). Stock at a subcontractor is
     * owned and valued, but never AVAILABLE: see isPickable().
     */
    public function holdsStock(): bool
    {
        return $this === self::Internal || $this === self::Transit || $this === self::Subcontractor;
    }

    /**
     * Stock here counts towards available qty, reservations, picking, replenishment and planning supply.
     * Subcontractor (and transit) stock does not.
     */
    public function isPickable(): bool
    {
        return $this === self::Internal;
    }

    /**
     * Values of the stock-holding types (valuation, BIR list, inventory book, stock counts).
     *
     * @return list<string>
     */
    public static function holdingValues(): array
    {
        return [self::Internal->value, self::Transit->value, self::Subcontractor->value];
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
            self::Subcontractor => null,
        };
    }
}
