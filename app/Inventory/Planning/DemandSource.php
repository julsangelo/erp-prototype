<?php

namespace App\Inventory\Planning;

use Carbon\CarbonImmutable;

/**
 * Independent demand that material planning nets against stock (e.g. open sales orders, added by the
 * Sales module). Register implementations in the container with the tag `inventory.demand_sources`.
 * The demand forecast (demand_forecasts) and the component demand of open production orders are built in.
 */
interface DemandSource
{
    public const string TAG = 'inventory.demand_sources';

    /**
     * Open demand for one item due between the two dates (inclusive), in the item's base UoM.
     *
     * @return list<array{date: CarbonImmutable, qty_base: string, source_type: string, source_id: int}>
     */
    public function openDemand(int $itemId, CarbonImmutable $from, CarbonImmutable $to): array;
}
