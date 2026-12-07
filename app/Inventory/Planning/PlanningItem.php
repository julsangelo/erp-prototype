<?php

namespace App\Inventory\Planning;

use Carbon\CarbonImmutable;

/**
 * One item as the planning engine sees it. Quantities are decimal strings in the item's base UoM.
 */
final readonly class PlanningItem
{
    /**
     * @param  array<int, string>  $components  component item id => qty per ONE base unit of this item (scrap included, phantoms exploded)
     * @param  list<array{date: CarbonImmutable, qty: string}>  $demand  independent demand (forecast, orders, open production order components)
     * @param  list<array{date: CarbonImmutable, qty: string, source_type: string, source_id: int}>  $receipts  scheduled receipts (open supply)
     */
    public function __construct(
        public int $id,
        public bool $make = false,
        public string $available = '0',
        public string $safetyStock = '0',
        public int $leadTimeDays = 0,
        public LotSizing $lotSizing = LotSizing::LotForLot,
        public ?string $lotSize = null,
        public ?string $moq = null,
        public ?string $multiple = null,
        public int $precision = 4,
        public array $components = [],
        public array $demand = [],
        public array $receipts = [],
    ) {}

    /** Lead time in whole weekly buckets (rounded up). */
    public function leadTimeWeeks(): int
    {
        return intdiv(max(0, $this->leadTimeDays) + 6, 7);
    }
}
