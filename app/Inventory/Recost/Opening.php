<?php

namespace App\Inventory\Recost;

/**
 * Posted valuation of an item right after one of its moves (the anchor), where date order and posting order of
 * the item's moves agree; a replay can start there instead of at the item's first move.
 */
final readonly class Opening
{
    public function __construct(
        public int $afterMoveId,
        public string $qty,
        public string $total,
        public string $average,
    ) {}
}
