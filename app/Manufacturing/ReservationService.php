<?php

namespace App\Manufacturing;

use App\Inventory\Enums\LotStatus;
use App\Manufacturing\Enums\ReservationStatus;
use App\Models\Location;
use App\Models\Lot;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\Reservation;
use App\Models\StockBalance;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Sets stock aside for a source (production order). Keeps stock_balances.qty_reserved in sync in the
 * caller's transaction; balance rows are locked in PostingService order (item_id, location_id, lot_key).
 * Consumption by stock moves happens in PostingService::consumeReservations().
 */
class ReservationService
{
    /**
     * Reserve up to $qty base units of the item at the location (exact location; released lots, earliest
     * expiry first). Returns the quantity actually reserved (min of requested and available).
     * Quarantine, transit and subcontractor locations are never reserved from.
     */
    public function reserve(Model $source, int $itemId, Location $location, BigDecimal $qty): BigDecimal
    {
        if ($qty->isNegativeOrZero() || $location->is_quarantine || ! $location->type->isPickable()) {
            return BigDecimal::zero();
        }

        return DB::transaction(function () use ($source, $itemId, $location, $qty): BigDecimal {
            $balances = StockBalance::query()
                ->where('item_id', $itemId)
                ->where('location_id', $location->id)
                ->orderBy('item_id')
                ->orderBy('location_id')
                ->orderBy('lot_key')
                ->lockForUpdate()
                ->get();
            $lots = Lot::query()->whereIn('id', $balances->pluck('lot_id')->filter())->get()->keyBy('id');

            $ordered = $balances->sortBy(function (StockBalance $balance) use ($lots): string {
                $lot = $balance->lot_id === null ? null : $lots->get($balance->lot_id);

                return ($lot?->expiry_date?->format('Y-m-d') ?? '9999-12-31').'-'.str_pad((string) $balance->lot_key, 12, '0', STR_PAD_LEFT);
            });

            $remaining = $qty;

            foreach ($ordered as $balance) {
                if ($remaining->isNegativeOrZero()) {
                    break;
                }

                $lot = $balance->lot_id === null ? null : $lots->get($balance->lot_id);

                if ($lot !== null && $lot->qc_status !== LotStatus::Released) {
                    continue;
                }

                $free = BigDecimal::of($balance->qty_on_hand)->minus($balance->qty_reserved);

                if ($free->isNegativeOrZero()) {
                    continue;
                }

                $take = $free->isLessThan($remaining) ? $free : $remaining;
                $balance->qty_reserved = (string) BigDecimal::of($balance->qty_reserved)->plus($take)->toScale(4);
                $balance->save();

                $reservation = new Reservation([
                    'item_id' => $itemId,
                    'location_id' => $location->id,
                    'lot_id' => $balance->lot_id,
                    'lot_key' => $balance->lot_key,
                    'qty' => (string) $take->toScale(4),
                    'status' => ReservationStatus::Open,
                ]);
                $reservation->company_id = $balance->company_id;
                $reservation->source()->associate($source);
                $reservation->save();

                $remaining = $remaining->minus($take);
            }

            return $qty->minus($remaining)->toScale(4, RoundingMode::HalfUp);
        });
    }

    /**
     * Release up to $qty of the source's open reservations of one item (newest first), e.g. when a subcontract order's
     * quantity goes down or components were sent. Returns the quantity released.
     */
    public function reduce(Model $source, int $itemId, BigDecimal $qty): BigDecimal
    {
        if ($qty->isNegativeOrZero()) {
            return BigDecimal::zero();
        }

        return DB::transaction(function () use ($source, $itemId, $qty): BigDecimal {
            $reservations = Reservation::query()
                ->where('source_type', $source->getMorphClass())
                ->where('source_id', $source->getKey())
                ->where('item_id', $itemId)
                ->where('status', ReservationStatus::Open)
                ->orderBy('item_id')
                ->orderBy('location_id')
                ->orderBy('lot_key')
                ->lockForUpdate()
                ->get()
                ->sortByDesc('id');
            $remaining = $qty;

            foreach ($reservations as $reservation) {
                if ($remaining->isNegativeOrZero()) {
                    break;
                }

                $open = BigDecimal::of($reservation->qty);
                $take = $open->isLessThan($remaining) ? $open : $remaining;
                $balance = StockBalance::query()
                    ->where('item_id', $reservation->item_id)
                    ->where('location_id', $reservation->location_id)
                    ->where('lot_key', $reservation->lot_key)
                    ->lockForUpdate()
                    ->first();

                if ($balance !== null) {
                    $left = BigDecimal::of($balance->qty_reserved)->minus($take);
                    $balance->qty_reserved = (string) ($left->isNegative() ? BigDecimal::zero() : $left)->toScale(4);
                    $balance->save();
                }

                $rest = $open->minus($take);
                $reservation->qty = (string) $rest->toScale(4);
                $reservation->status = $rest->isZero() ? ReservationStatus::Released : ReservationStatus::Open;

                if ($rest->isZero()) {
                    $reservation->qty = (string) $open->toScale(4);
                }

                $reservation->save();
                $remaining = $remaining->minus($take);
            }

            return $qty->minus($remaining)->toScale(4, RoundingMode::HalfUp);
        });
    }

    /** Release every open reservation of the source (cancel / close). */
    public function releaseAll(Model $source): void
    {
        DB::transaction(function () use ($source): void {
            $reservations = Reservation::query()
                ->where('source_type', $source->getMorphClass())
                ->where('source_id', $source->getKey())
                ->where('status', ReservationStatus::Open)
                ->orderBy('item_id')
                ->orderBy('location_id')
                ->orderBy('lot_key')
                ->lockForUpdate()
                ->get();

            foreach ($reservations as $reservation) {
                $balance = StockBalance::query()
                    ->where('item_id', $reservation->item_id)
                    ->where('location_id', $reservation->location_id)
                    ->where('lot_key', $reservation->lot_key)
                    ->lockForUpdate()
                    ->first();

                if ($balance !== null) {
                    $left = BigDecimal::of($balance->qty_reserved)->minus($reservation->qty);
                    $balance->qty_reserved = (string) ($left->isNegative() ? BigDecimal::zero() : $left)->toScale(4);
                    $balance->save();
                }

                $reservation->status = ReservationStatus::Released;
                $reservation->save();
            }
        });
    }

    /**
     * Release the open reservations held on the given lots (recall / quality block) and refresh the
     * reserved quantity shown on the production order materials they belonged to.
     *
     * @param  list<int>  $lotIds
     */
    public function releaseForLots(array $lotIds): void
    {
        if ($lotIds === []) {
            return;
        }

        DB::transaction(function () use ($lotIds): void {
            $reservations = Reservation::query()
                ->whereIn('lot_id', $lotIds)
                ->where('status', ReservationStatus::Open)
                ->orderBy('item_id')
                ->orderBy('location_id')
                ->orderBy('lot_key')
                ->lockForUpdate()
                ->get();
            $orders = [];

            foreach ($reservations as $reservation) {
                $balance = StockBalance::query()
                    ->where('item_id', $reservation->item_id)
                    ->where('location_id', $reservation->location_id)
                    ->where('lot_key', $reservation->lot_key)
                    ->lockForUpdate()
                    ->first();

                if ($balance !== null) {
                    $left = BigDecimal::of($balance->qty_reserved)->minus($reservation->qty);
                    $balance->qty_reserved = (string) ($left->isNegative() ? BigDecimal::zero() : $left)->toScale(4);
                    $balance->save();
                }

                $reservation->status = ReservationStatus::Released;
                $reservation->save();

                if ($reservation->source_type === (new ProductionOrder)->getMorphClass()) {
                    $orders[$reservation->source_id][$reservation->item_id] = true;
                }
            }

            foreach ($orders as $orderId => $items) {
                foreach (array_keys($items) as $itemId) {
                    $open = Reservation::query()
                        ->where('source_type', (new ProductionOrder)->getMorphClass())
                        ->where('source_id', $orderId)
                        ->where('item_id', $itemId)
                        ->where('status', ReservationStatus::Open)
                        ->sum('qty');
                    ProductionOrderMaterial::query()
                        ->where('production_order_id', $orderId)
                        ->where('item_id', $itemId)
                        ->update(['reserved_qty' => (string) BigDecimal::of((string) $open)->toScale(4)]);
                }
            }
        });
    }

    /**
     * Open reserved quantity of the source per item id.
     *
     * @return array<int, BigDecimal>
     */
    public function openByItem(Model $source): array
    {
        $totals = [];

        $rows = Reservation::query()
            ->where('source_type', $source->getMorphClass())
            ->where('source_id', $source->getKey())
            ->where('status', ReservationStatus::Open)
            ->get(['item_id', 'qty']);

        foreach ($rows as $row) {
            $totals[$row->item_id] = ($totals[$row->item_id] ?? BigDecimal::zero())->plus($row->qty);
        }

        return $totals;
    }
}
