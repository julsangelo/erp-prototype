<?php

namespace App\Inventory;

use App\Inventory\Enums\Feature;

/**
 * Features that cannot be switched off because data already depends on them.
 */
class FeatureLocks
{
    /** @return list<Feature> */
    public function locked(): array
    {
        return [];
    }

    public function isLocked(Feature $feature): bool
    {
        return in_array($feature, $this->locked(), true);
    }
}
