<?php

namespace App\Inventory\Enums;

use App\Models\InventorySetting;

enum DocumentType: string
{
    case Receipt = 'receipt';
    case Delivery = 'delivery';
    case Transfer = 'transfer';
    case Adjustment = 'adjustment';
    case Scrap = 'scrap';
    case OpeningBalance = 'opening_balance';
    case ProductionIssue = 'production_issue';
    case ProductionReturn = 'production_return';
    case ProductionOutput = 'production_output';
    case CountAdjustment = 'count_adjustment';
    case VendorReturn = 'vendor_return';
    /**
     * Supplier delivers straight to our customer (or the customer returns to the supplier): one move per line
     * between the Supplier and Customer virtual locations, no stock or valuation change. Created by Purchasing.
     */
    case Dropship = 'dropship';

    public function label(): string
    {
        return match ($this) {
            self::Receipt => 'Goods receipt',
            self::Delivery => 'Goods issue / delivery',
            self::Transfer => 'Transfer',
            self::Adjustment => 'Adjustment',
            self::Scrap => 'Scrap / write-off',
            self::OpeningBalance => 'Opening balance',
            self::ProductionIssue => 'Issue to production',
            self::ProductionReturn => 'Return from production',
            self::ProductionOutput => 'Production output',
            self::CountAdjustment => 'Count adjustment',
            self::VendorReturn => 'Return to vendor',
            self::Dropship => 'Drop-ship',
        };
    }

    public function prefix(): string
    {
        return match ($this) {
            self::Receipt => 'GR',
            self::Delivery => 'GI',
            self::Transfer => 'TR',
            self::Adjustment => 'AJ',
            self::Scrap => 'SC',
            self::OpeningBalance => 'OB',
            self::ProductionIssue => 'PI',
            self::ProductionReturn => 'PR',
            self::ProductionOutput => 'PO',
            self::CountAdjustment => 'CA',
            self::VendorReturn => 'RV',
            self::Dropship => 'DS',
        };
    }

    /**
     * Types a user can create by hand on the document screen in phase 1.
     *
     * @return list<self>
     */
    public static function manual(): array
    {
        return [self::Receipt, self::Delivery, self::Transfer, self::Adjustment, self::Scrap];
    }

    /**
     * Types shown in list filters (documents, movements): the manual types plus those other flows create.
     * Vendor returns and drop-ship documents are created by Purchasing only, never on the Inventory create screen.
     *
     * @return list<self>
     */
    public static function listed(): array
    {
        return [...self::manual(), self::OpeningBalance, self::VendorReturn, self::Dropship];
    }

    public function needsApproval(InventorySetting $settings): bool
    {
        return match ($this) {
            self::OpeningBalance => true,
            self::Adjustment, self::Scrap, self::CountAdjustment => $settings->enabled(Feature::AdjustmentApproval),
            default => false,
        };
    }

    /** Permission key an approver must hold. */
    public function approvalPermission(): string
    {
        return $this === self::CountAdjustment ? 'inventory.counts.approve' : 'inventory.adjustments.approve';
    }

    /**
     * Location type the stock comes from when it is not an internal location (null = internal).
     * Adjustments use either direction per line, so both sides are open.
     */
    public function sourceType(): ?LocationType
    {
        return match ($this) {
            self::Receipt => LocationType::Supplier,
            self::OpeningBalance => LocationType::Adjustment,
            self::ProductionOutput, self::ProductionReturn => LocationType::Production,
            default => null,
        };
    }

    /** Location type the stock goes to when it is not an internal location (null = internal). */
    public function destinationType(): ?LocationType
    {
        return match ($this) {
            self::Delivery => LocationType::Customer,
            self::VendorReturn => LocationType::Supplier,
            self::Scrap => LocationType::Scrap,
            self::ProductionIssue => LocationType::Production,
            default => null,
        };
    }

    public function isAdjustment(): bool
    {
        return $this === self::Adjustment || $this === self::CountAdjustment;
    }

    /**
     * Outbound moves of these types need AVAILABLE stock (released lots outside quarantine locations).
     * Transfers, scrap, loss adjustments and vendor returns may move quarantined stock.
     */
    public function requiresReleasedStock(): bool
    {
        return $this === self::Delivery || $this === self::ProductionIssue;
    }

    /**
     * Receipt, opening-balance and adjustment GAIN lines may leave the unit cost blank (clerks never see
     * costs); posting then falls back to the item's standard cost, else its current moving average.
     * The approver (who can see costs) sees that cost before approving.
     */
    public function unitCostIsOptional(): bool
    {
        return in_array($this, [self::Receipt, self::OpeningBalance, self::Adjustment, self::CountAdjustment], true);
    }

    /** Lines of these types carry the unit cost of stock that enters from outside. */
    public function takesUnitCost(): bool
    {
        return in_array($this, [self::Receipt, self::Adjustment, self::OpeningBalance, self::ProductionOutput, self::CountAdjustment], true);
    }

    /**
     * Lines of these types keep the unit cost entered on them: inbound cost (takesUnitCost) or, for a vendor
     * return, the original receipt cost the supplier credits (GRNI side; the stock itself leaves at average).
     * Drop-ship lines carry the PO price (required): it is the only value of the move.
     */
    public function recordsLineCost(): bool
    {
        return $this->takesUnitCost() || $this === self::VendorReturn || $this === self::Dropship;
    }
}
