<?php

namespace App\Inventory\Posting;

use App\Models\Item;
use App\Models\Location;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use Brick\Math\BigDecimal;

/**
 * One planned stock move: a document line travelling from one location to another.
 */
final class Leg
{
    public ?int $lotId;

    public ?int $serialId = null;

    /**
     * @param  StockMove|null  $costFrom  Copy unit and total cost from this move (receive leg, reversal).
     */
    public function __construct(
        public readonly StockDocumentLine $line,
        public readonly Item $item,
        public readonly Location $from,
        public readonly Location $to,
        public readonly BigDecimal $qty,
        ?int $lotId,
        public readonly ?StockMove $costFrom = null,
        public readonly bool $isReversal = false,
    ) {
        $this->lotId = $lotId;
    }

    public function isInbound(): bool
    {
        return ! $this->from->holdsStock() && $this->to->holdsStock();
    }

    public function isOutbound(): bool
    {
        return $this->from->holdsStock() && ! $this->to->holdsStock();
    }

    public function crossesBoundary(): bool
    {
        return $this->isInbound() || $this->isOutbound();
    }
}
