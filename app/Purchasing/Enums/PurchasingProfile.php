<?php

namespace App\Purchasing\Enums;

enum PurchasingProfile: string
{
    case Manufacturing = 'manufacturing';
    case Retail = 'retail';
    case Distribution = 'distribution';
    case FoodPharma = 'food_pharma';
    case Services = 'services';

    public function label(): string
    {
        return match ($this) {
            self::Manufacturing => 'Manufacturing',
            self::Retail => 'Retail',
            self::Distribution => 'Distribution',
            self::FoodPharma => 'Food / Pharma',
            self::Services => 'Services',
        };
    }

    /**
     * Mockup preset per feature: "on" is switched on by the preset, "opt" is a common
     * optional extra and "off" is rarely used. Only "on" features are pre-set.
     */
    public function presetLevel(PurchasingFeature $feature): string
    {
        $levels = match ($this) {
            self::Manufacturing => ['on', 'on', 'on', 'off', 'opt', 'opt', 'opt', 'on', 'on', 'on'],
            self::Retail => ['on', 'opt', 'off', 'on', 'off', 'opt', 'opt', 'on', 'on', 'on'],
            self::Distribution => ['on', 'on', 'on', 'on', 'off', 'on', 'on', 'on', 'on', 'on'],
            self::FoodPharma => ['on', 'on', 'on', 'off', 'opt', 'opt', 'opt', 'on', 'on', 'on'],
            self::Services => ['off', 'opt', 'opt', 'off', 'off', 'off', 'off', 'on', 'opt', 'off'],
        };

        $position = array_search($feature, PurchasingFeature::cases(), true);

        return $levels[is_int($position) ? $position : 0];
    }

    /** @return list<PurchasingFeature> */
    public function presetFeatures(): array
    {
        return array_values(array_filter(
            PurchasingFeature::cases(),
            fn (PurchasingFeature $feature): bool => $this->presetLevel($feature) === 'on',
        ));
    }

    public function defaultMatchMode(): MatchMode
    {
        return $this === self::Services ? MatchMode::TwoWay : MatchMode::ThreeWay;
    }
}
