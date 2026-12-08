<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\Tracking;
use App\Models\ItemUomConversion;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\Warehouse;
use Illuminate\Database\Eloquent\Builder;

/**
 * Features that cannot be switched off because data already depends on them.
 */
class FeatureLocks
{
    /** @return list<Feature> */
    public function locked(): array
    {
        $locked = [];

        if (Warehouse::query()->count() > 1) {
            $locked[] = Feature::MultiWarehouse;
        }

        if (StockDocument::query()->where('status', DocumentStatus::InTransit)->exists()) {
            $locked[] = Feature::TwoStepTransfers;
        }

        if ($this->trackedItemsMoved(Tracking::Lot)) {
            $locked[] = Feature::Lots;
        }

        if ($this->trackedItemsMoved(Tracking::Serial)) {
            $locked[] = Feature::Serials;
        }

        if (ItemUomConversion::query()->exists()) {
            $locked[] = Feature::MultiUom;
        }

        return $locked;
    }

    public function isLocked(Feature $feature): bool
    {
        return in_array($feature, $this->locked(), true);
    }

    private function trackedItemsMoved(Tracking $tracking): bool
    {
        return StockMove::query()
            ->whereHas('item', fn (Builder $query) => $query->where('tracking', $tracking))
            ->exists();
    }
}
