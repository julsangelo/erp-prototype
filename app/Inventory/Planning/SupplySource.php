<?php

namespace App\Inventory\Planning;

use Carbon\CarbonImmutable;

/**
 * Open supply that material planning and replenishment count as scheduled receipts.
 *
 * Implementations are registered in the container with the tag
 * `inventory.supply_sources` (see AppServiceProvider / the module's provider).
 */
interface SupplySource
{
    public const string TAG = 'inventory.supply_sources';

    /**
     * Open supply for one item expected between the two dates (inclusive), in the item's base UoM.
     *
     * @return list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}>
     */
    public function openSupply(int $itemId, CarbonImmutable $from, CarbonImmutable $to): array;
}
