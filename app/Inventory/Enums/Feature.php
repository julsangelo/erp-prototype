<?php

namespace App\Inventory\Enums;

enum Feature: string
{
    case MultiWarehouse = 'multi_warehouse';
    case Bins = 'bins';
    case TwoStepTransfers = 'two_step_transfers';
    case Lots = 'lots';
    case Expiry = 'expiry';
    case Serials = 'serials';
    case QualityHold = 'quality_hold';
    case MultiUom = 'multi_uom';
    case Variants = 'variants';
    case Manufacturing = 'manufacturing';
    case AdjustmentApproval = 'adjustment_approval';
    case NegativeStock = 'negative_stock';

    /**
     * Group titles in display order.
     *
     * @return list<string>
     */
    public static function groups(): array
    {
        return ['Warehouses', 'Tracking', 'Products', 'Operations'];
    }

    /**
     * Every feature keyed by its value, true when it is in the enabled list.
     *
     * @param  list<self>  $enabled
     * @return array<string, bool>
     */
    public static function map(array $enabled): array
    {
        $map = [];

        foreach (self::cases() as $feature) {
            $map[$feature->value] = in_array($feature, $enabled, true);
        }

        return $map;
    }

    public function label(): string
    {
        return match ($this) {
            self::MultiWarehouse => 'Multiple warehouses',
            self::Bins => 'Bin / storage locations',
            self::TwoStepTransfers => 'Two-step transfers',
            self::Lots => 'Lots / batches',
            self::Expiry => 'Expiry dates and FEFO',
            self::Serials => 'Serial numbers',
            self::QualityHold => 'Quality hold',
            self::MultiUom => 'Multiple units of measure',
            self::Variants => 'Variants',
            self::Manufacturing => 'Manufacturing',
            self::AdjustmentApproval => 'Approval for adjustments and scrap',
            self::NegativeStock => 'Allow negative stock',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::MultiWarehouse => 'More than one warehouse or branch',
            self::Bins => 'Racks, shelves and zones inside a warehouse',
            self::TwoStepTransfers => 'Stock goes through a transit location between warehouses',
            self::Lots => 'Track stock by lot for recall and traceability',
            self::Expiry => 'Pick the first-expiring lot first; alerts before expiry',
            self::Serials => 'One unique number per unit',
            self::QualityHold => 'New stock waits in quarantine until released',
            self::MultiUom => 'Buy in cases, stock in pieces',
            self::Variants => 'Size and colour versions of one product',
            self::Manufacturing => 'Bills of materials and production orders',
            self::AdjustmentApproval => 'The person who creates it cannot approve it',
            self::NegativeStock => 'Never allowed for lot or serial items',
        };
    }

    public function group(): string
    {
        return match ($this) {
            self::MultiWarehouse, self::Bins, self::TwoStepTransfers => 'Warehouses',
            self::Lots, self::Expiry, self::Serials, self::QualityHold => 'Tracking',
            self::MultiUom, self::Variants => 'Products',
            self::Manufacturing, self::AdjustmentApproval, self::NegativeStock => 'Operations',
        };
    }
}
