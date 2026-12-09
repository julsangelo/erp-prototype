<?php

namespace App\Inventory\Recost;

use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\PostingAction;
use App\Models\Item;
use App\Models\PostingRequest;
use App\Models\StockMove;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Replays one moving-average item's company-wide moves in DATE order (tie-break: move id, i.e. posting order),
 * in memory, with the exact arithmetic of PostingService::costOf() and ::revalue():
 *
 * - inbound value moves keep their own posted cost and re-average (or reset the average after short stock);
 * - outbound moves that cross the company boundary (customer, production, scrap, adjustment, supplier) dated
 *   on or after the from-date get a new cost: the replayed average, or the remaining value for the last units;
 * - outbound moves before the from-date and reversals (which copy the cost of the move they reverse) keep their
 *   posted cost;
 * - transfers between stock-holding locations (internal, transit, subcontractor) and drop-ship moves do not
 *   touch the item's valuation, so they are skipped;
 * - the residuals of revalue() (value left at qty 0, negative stock re-costed by the next receipt, …) follow the
 *   same rules;
 * - the on-hand share of receipt revaluations (late landed cost, supplier price differences; no stock move) is
 *   re-applied at its POSTING position, right after the last move of the item posted before it, so a late cost
 *   never shifts the average of earlier issues (its used share was already split by use: no double counting).
 *
 * With no back-dated moves, date order equals posting order and the replay reproduces the posted costs and
 * the current item_valuations row exactly.
 */
class RecostReplayer
{
    private BigDecimal $qty;

    private BigDecimal $total;

    private BigDecimal $average;

    /**
     * @param  array<int, LocationType>  $locationTypes  location id => type
     */
    public function replay(Item $item, string $fromDate, array $locationTypes): ItemReplay
    {
        $this->qty = BigDecimal::zero();
        $this->total = BigDecimal::zero();
        $this->average = BigDecimal::zero();

        $revaluations = $this->revaluationsAfterMove($item);
        $changes = [];
        $replayed = 0;
        $hasLaterOutbound = false;
        $lastDate = null;

        // Eloquent casts read the decimals as strings on every driver (SQLite hands back floats otherwise).
        $moves = StockMove::query()
            ->where('item_id', $item->id)
            ->orderBy('posted_at')
            ->orderBy('id')
            ->select(['id', 'from_location_id', 'to_location_id', 'qty_base', 'unit_cost', 'total_cost', 'posted_at', 'reversal_of_id']);

        foreach ($moves->lazy(1000) as $move) {
            $date = $move->posted_at->toDateString();
            $inWindow = $date >= $fromDate;

            if ($inWindow) {
                $replayed++;
                $lastDate = $date;
            }

            $fromHolds = ($locationTypes[$move->from_location_id] ?? LocationType::Internal)->holdsStock();
            $toHolds = ($locationTypes[$move->to_location_id] ?? LocationType::Internal)->holdsStock();

            if ($fromHolds !== $toHolds) {
                $inbound = $toHolds;
                $reversal = $move->reversal_of_id !== null;
                $recost = ! $inbound && ! $reversal && $inWindow;
                [$unit, $total] = $this->apply($move, $inbound, $reversal, $recost);

                if (! $inbound && ! $reversal && $date > $fromDate) {
                    $hasLaterOutbound = true;
                }

                if ($recost) {
                    $difference = $total->minus(BigDecimal::of($move->total_cost));

                    if (! $difference->isZero()) {
                        $changes[] = [
                            'move_id' => $move->id,
                            'date' => $date,
                            'qty' => (string) BigDecimal::of($move->qty_base)->toScale(4),
                            'old_unit_cost' => (string) BigDecimal::of($move->unit_cost)->toScale(6, RoundingMode::HalfUp),
                            'new_unit_cost' => (string) $unit->toScale(6, RoundingMode::HalfUp),
                            'difference' => (string) $difference->toScale(4, RoundingMode::HalfUp),
                        ];
                    }
                }
            }

            foreach ($revaluations[$move->id] ?? [] as $amount) {
                $this->revalueOnHand($amount);
            }
        }

        return new ItemReplay(
            (string) $this->qty->toScale(4),
            (string) $this->total->toScale(4, RoundingMode::HalfUp),
            (string) $this->average->toScale(6, RoundingMode::HalfUp),
            $replayed,
            $hasLaterOutbound,
            $lastDate,
            $changes,
        );
    }

    /**
     * PostingService::costOf() for the replay, then ::revalue().
     *
     * @return array{0: BigDecimal, 1: BigDecimal} unit cost (6 dp) and total cost (4 dp) of the move
     */
    private function apply(StockMove $move, bool $inbound, bool $reversal, bool $recost): array
    {
        $qty = BigDecimal::of($move->qty_base);

        if (! $recost || $qty->isZero()) {
            $unit = BigDecimal::of($move->unit_cost);
            $total = BigDecimal::of($move->total_cost);
        } elseif ($this->qty->isEqualTo($qty)) {
            // The last units take the remaining value.
            $total = $this->total->toScale(4, RoundingMode::HalfUp);
            $unit = $total->dividedBy($qty, 6, RoundingMode::HalfUp);
        } else {
            $unit = $this->average->toScale(6, RoundingMode::HalfUp);
            $total = $qty->multipliedBy($unit)->toScale(4, RoundingMode::HalfUp);
        }

        $this->revalue($inbound, $reversal, $qty, $unit, $total);

        return [$unit, $total];
    }

    /** Same arithmetic as PostingService::revalue() on the in-memory state. */
    private function revalue(bool $inbound, bool $reversal, BigDecimal $legQty, BigDecimal $unitCost, BigDecimal $totalCost): void
    {
        $before = $this->qty;
        $qty = $before;
        $total = $this->total;
        $average = $this->average;

        if ($inbound) {
            if (! $reversal) {
                $average = $qty->isNegativeOrZero()
                    ? $unitCost
                    : $qty->multipliedBy($average)->plus($legQty->multipliedBy($unitCost))
                        ->dividedBy($qty->plus($legQty), 6, RoundingMode::HalfUp);
            }

            $qty = $qty->plus($legQty);
            $total = $total->plus($totalCost);
        } else {
            $qty = $qty->minus($legQty);
            $total = $total->minus($totalCost);
        }

        $target = $total;

        if ($qty->isZero()) {
            $target = BigDecimal::zero();
        } elseif ($inbound && ! $reversal && $before->isNegative()) {
            $target = $qty->multipliedBy($average);
        } elseif ($reversal && $qty->isPositive()) {
            if ($total->isNegative()) {
                $target = BigDecimal::zero();
            }

            $average = $target->dividedBy($qty, 6, RoundingMode::HalfUp);
        }

        $this->qty = $qty->toScale(4);
        $this->total = $target->toScale(4, RoundingMode::HalfUp);
        $this->average = $average->toScale(6, RoundingMode::HalfUp);
    }

    /** ReceiptRevaluationService::applyToStock() on the in-memory state. */
    private function revalueOnHand(BigDecimal $amount): void
    {
        $this->total = $this->total->plus($amount)->toScale(4, RoundingMode::HalfUp);

        if (! $this->qty->isZero()) {
            $this->average = $this->total->dividedBy($this->qty, 6, RoundingMode::HalfUp);
        }
    }

    /**
     * On-hand shares of the item's receipt revaluations, keyed by the id of the item's last move posted before
     * the revaluation (posting order = posting_requests id).
     *
     * @return array<int, list<BigDecimal>>
     */
    private function revaluationsAfterMove(Item $item): array
    {
        $events = [];
        $requests = PostingRequest::query()->where('action', PostingAction::Revalue)->orderBy('id')->get(['id', 'result']);

        foreach ($requests as $request) {
            $lines = $request->result['lines'] ?? [];
            $amount = BigDecimal::zero();

            foreach (is_array($lines) ? $lines : [] as $line) {
                if (is_array($line) && (int) ($line['item_id'] ?? 0) === $item->id && is_numeric($line['to_inventory'] ?? null)) {
                    $amount = $amount->plus((string) $line['to_inventory']);
                }
            }

            if ($amount->isZero()) {
                continue;
            }

            $after = DB::table('stock_moves')
                ->join('posting_requests', 'posting_requests.result_document_id', '=', 'stock_moves.document_id')
                ->where('stock_moves.item_id', $item->id)
                ->where('posting_requests.id', '<', $request->id)
                ->max('stock_moves.id');

            if (is_numeric($after)) {
                $events[(int) $after][] = $amount;
            }
        }

        return $events;
    }
}
