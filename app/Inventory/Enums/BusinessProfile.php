<?php

namespace App\Inventory\Enums;

enum BusinessProfile: string
{
    case Manufacturing = 'manufacturing';
    case Retail = 'retail';
    case Distribution = 'distribution';
    case FoodPharma = 'food_pharma';

    public function label(): string
    {
        return match ($this) {
            self::Manufacturing => 'Manufacturing',
            self::Retail => 'Retail',
            self::Distribution => 'Distribution',
            self::FoodPharma => 'Food / Pharma',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::Manufacturing => 'BOMs, production orders, lots, QC hold',
            self::Retail => 'Variants, barcodes, serials, simple stock',
            self::Distribution => 'Many warehouses, bins, two-step transfers',
            self::FoodPharma => 'Lots and expiry required, FEFO, quarantine',
        };
    }

    /** @return list<Feature> */
    public function presetFeatures(): array
    {
        return match ($this) {
            self::Manufacturing => [
                Feature::MultiWarehouse, Feature::Lots, Feature::Expiry, Feature::MultiUom,
                Feature::QualityHold, Feature::Manufacturing, Feature::AdjustmentApproval,
            ],
            self::Retail => [
                Feature::MultiUom, Feature::Serials, Feature::Variants, Feature::AdjustmentApproval,
            ],
            self::Distribution => [
                Feature::MultiWarehouse, Feature::Bins, Feature::TwoStepTransfers, Feature::Lots,
                Feature::MultiUom, Feature::AdjustmentApproval,
            ],
            self::FoodPharma => [
                Feature::MultiWarehouse, Feature::Bins, Feature::TwoStepTransfers, Feature::Lots,
                Feature::Expiry, Feature::MultiUom, Feature::QualityHold, Feature::AdjustmentApproval,
            ],
        };
    }
}
