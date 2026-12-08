<?php

namespace App\Inventory;

use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Models\StockBalance;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Read-side stock figures. Available = on hand − reserved − held (lot not released, a quarantine location, or stock
 * at a subcontractor: owned and valued, but never available).
 */
class StockFigures
{
    /**
     * Balances in stock-holding locations with non-zero quantity.
     *
     * @return Builder<StockBalance>
     */
    public function balances(): Builder
    {
        return StockBalance::query()
            ->where('qty_on_hand', '!=', 0)
            ->whereHas('location', fn (Builder $query) => $query->whereIn('type', LocationType::holdingValues()));
    }

    /**
     * @param  array<int, int>  $itemIds
     * @return array<int, array{on_hand: BigDecimal, reserved: BigDecimal, available: BigDecimal, value: BigDecimal}>
     */
    public function forItems(array $itemIds): array
    {
        $figures = [];

        if ($itemIds === []) {
            return $figures;
        }

        $balances = $this->balances()->with(['location', 'lot'])->whereIn('item_id', $itemIds)->get();

        foreach ($itemIds as $itemId) {
            $figures[$itemId] = $this->sum($balances->where('item_id', $itemId));
        }

        return $figures;
    }

    /**
     * @param  Collection<int, StockBalance>|iterable<StockBalance>  $balances
     * @return array{on_hand: BigDecimal, reserved: BigDecimal, available: BigDecimal, value: BigDecimal}
     */
    public function sum(iterable $balances): array
    {
        $onHand = BigDecimal::zero();
        $reserved = BigDecimal::zero();
        $available = BigDecimal::zero();
        $value = BigDecimal::zero();

        foreach ($balances as $balance) {
            $onHand = $onHand->plus($balance->qty_on_hand);
            $reserved = $reserved->plus($balance->qty_reserved);
            $available = $available->plus($this->available($balance));
            $value = $value->plus($balance->value);
        }

        return ['on_hand' => $onHand, 'reserved' => $reserved, 'available' => $available, 'value' => $value];
    }

    public function available(StockBalance $balance): BigDecimal
    {
        if ($this->isHeld($balance)) {
            return BigDecimal::zero();
        }

        $available = BigDecimal::of($balance->qty_on_hand)->minus($balance->qty_reserved);

        return $available->isNegative() ? BigDecimal::zero() : $available;
    }

    public function isHeld(StockBalance $balance): bool
    {
        return ($balance->location !== null && ($balance->location->is_quarantine || $balance->location->isSubcontractor()))
            || ($balance->lot !== null && $balance->lot->qc_status !== LotStatus::Released);
    }

    /** Status key of one balance: at_subcontractor, available, quarantine, blocked, rejected or expired. */
    public function status(StockBalance $balance): string
    {
        if ($balance->location !== null && $balance->location->isSubcontractor()) {
            return 'at_subcontractor';
        }

        if ($balance->lot !== null && $balance->lot->qc_status !== LotStatus::Released) {
            return $balance->lot->qc_status->value;
        }

        if ($balance->location !== null && $balance->location->is_quarantine) {
            return LotStatus::Quarantine->value;
        }

        if ($balance->lot?->expiry_date !== null && $balance->lot->expiry_date->lessThan(CarbonImmutable::today())) {
            return 'expired';
        }

        return 'available';
    }
}
