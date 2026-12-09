<?php

namespace App\Inventory\Recost;

use App\Inventory\AccountResolver;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\PostingAction;
use App\Inventory\PostingService;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\PostingRequest;
use App\Models\StockMove;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Generator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Replays one moving-average item's company-wide moves from the from-date in DATE order (tie-break: move id),
 * in memory, with the exact arithmetic of PostingService::costOf() and ::revalue():
 *
 * - inbound value moves keep their own posted cost and re-average (or reset the average after short stock);
 * - outbound moves that cross the company boundary (customer, production, scrap, adjustment, supplier) dated
 *   on or after the from-date get a new cost: the replayed average, or the remaining value for the last units;
 * - moves before the from-date keep their posted cost and are replayed in POSTING order (move id), which
 *   reproduces the posted valuation the window starts from;
 * - a reversal copies the cost of the move it reverses (PostingService::costOf() with costFrom), so it takes the
 *   original's REPLAYED cost; a reversed recosted issue therefore gets an offsetting change;
 * - transfers between stock-holding locations (internal, transit, subcontractor) and drop-ship moves do not
 *   touch the item's valuation, so they are skipped;
 * - the residuals of revalue() (value left at qty 0, negative stock re-costed by the next receipt, …) follow the
 *   same rules;
 * - the on-hand share of receipt revaluations (late landed cost, supplier price differences; no stock move) is
 *   re-applied at its POSTING position, right after the last move of the item posted before it, so a late cost
 *   never shifts the average of earlier issues (its used share was already split by use: no double counting).
 *
 * The replay starts from an Opening when one exists before the from-date (see opening()), so the work is bounded
 * by the moves after it rather than the item's whole history. With no back-dated moves, date order equals
 * posting order and the replay reproduces the posted costs and the current item_valuations row exactly.
 */
class RecostReplayer
{
    /** Candidate anchors tried before falling back to a replay from the item's first move. */
    private const int ANCHOR_CANDIDATES = 20;

    private BigDecimal $qty;

    private BigDecimal $total;

    private BigDecimal $average;

    public function __construct(private readonly AccountResolver $accounts) {}

    /**
     * On-hand shares of the receipt revaluations of the company that touch the items, keyed by item and by the id
     * of the item's last move posted before the revaluation (posting order = posting_requests id). Two queries
     * per job, whatever the number of items or revaluations.
     *
     * @param  list<int>  $itemIds
     * @return array<int, array<int, list<BigDecimal>>> item id => move id => amounts
     */
    public function revaluations(int $companyId, array $itemIds): array
    {
        if ($itemIds === []) {
            return [];
        }

        $wanted = array_flip($itemIds);
        $amounts = [];
        $requests = PostingRequest::query()
            ->where('action', PostingAction::Revalue)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('inventory_journal_entries')
                ->where('inventory_journal_entries.company_id', $companyId)
                ->whereColumn('inventory_journal_entries.source_type', 'posting_requests.source_type')
                ->whereColumn('inventory_journal_entries.source_id', 'posting_requests.source_id'))
            ->orderBy('id')
            ->get(['id', 'result']);

        foreach ($requests as $request) {
            $lines = $request->result['lines'] ?? [];

            foreach (is_array($lines) ? $lines : [] as $line) {
                $itemId = is_array($line) ? (int) ($line['item_id'] ?? 0) : 0;

                if (isset($wanted[$itemId]) && is_array($line) && is_numeric($line['to_inventory'] ?? null)) {
                    $amounts[$request->id][$itemId] = ($amounts[$request->id][$itemId] ?? BigDecimal::zero())->plus((string) $line['to_inventory']);
                }
            }
        }

        if ($amounts === []) {
            return [];
        }

        $positions = DB::table('posting_requests as revaluation')
            ->join('posting_requests as posting', 'posting.id', '<', 'revaluation.id')
            ->join('stock_moves as move', 'move.document_id', '=', 'posting.result_document_id')
            ->whereIn('revaluation.id', array_keys($amounts))
            ->whereIn('move.item_id', $itemIds)
            ->groupBy('revaluation.id', 'move.item_id')
            ->select(['revaluation.id as request_id', 'move.item_id'])
            ->selectRaw('max(move.id) as move_id')
            ->get();
        $events = [];

        foreach ($positions as $position) {
            $amount = $amounts[(int) $position->request_id][(int) $position->item_id] ?? null;

            if ($amount !== null && ! $amount->isZero()) {
                $events[(int) $position->item_id][(int) $position->move_id][] = $amount;
            }
        }

        return $events;
    }

    /**
     * The latest point before the from-date where the replay can start from posted figures: an outbound value
     * move (not a reversal, stock left after it) such that every earlier-dated move of the item was posted before
     * it and every later-dated move after it. Date order and posting order agree up to there, so the posted
     * valuation after it is the replay state: qty and value from the ledger (move costs, revaluation residuals,
     * revaluation shares), average = its own unit cost (an issue leaves the average unchanged).
     *
     * @param  array<int, LocationType>  $locationTypes
     * @param  array<int, list<BigDecimal>>  $revaluations  move id => amounts (this item)
     */
    public function opening(Item $item, string $fromDate, array $locationTypes, array $revaluations): ?Opening
    {
        $holding = $this->holding($locationTypes);

        if ($holding === []) {
            return null;
        }

        $candidates = $this->outbound(StockMove::query()->where('item_id', $item->id), $holding)
            ->where('posted_at', '<', $fromDate)
            ->whereNull('reversal_of_id')
            ->where('qty_base', '>', 0)
            ->orderByDesc('posted_at')
            ->orderByDesc('id')
            ->limit(self::ANCHOR_CANDIDATES)
            ->get(['id', 'posted_at', 'unit_cost']);

        foreach ($candidates as $anchor) {
            if (isset($revaluations[$anchor->id])) {
                continue;
            }

            $date = $anchor->posted_at->toDateString();
            $earlierMax = StockMove::query()->where('item_id', $item->id)->where('posted_at', '<', $date)->max('id');
            $laterMin = StockMove::query()->where('item_id', $item->id)->where('posted_at', '>', $date)->min('id');

            if ((is_numeric($earlierMax) && (int) $earlierMax > $anchor->id) || (is_numeric($laterMin) && (int) $laterMin < $anchor->id)) {
                continue;
            }

            $prefix = fn (): Builder => StockMove::query()->where('item_id', $item->id)->where('id', '<=', $anchor->id);
            $qty = $this->sum($this->inbound($prefix(), $holding), 'qty_base')
                ->minus($this->sum($this->outbound($prefix(), $holding), 'qty_base'));

            if ($qty->isZero()) {
                continue;
            }

            $residuals = $this->residuals($item, $anchor->id);

            if ($residuals === null) {
                return null;
            }

            $total = $this->sum($this->inbound($prefix(), $holding), 'total_cost')
                ->minus($this->sum($this->outbound($prefix(), $holding), 'total_cost'))
                ->minus($residuals);

            foreach ($revaluations as $moveId => $amounts) {
                if ($moveId <= $anchor->id) {
                    foreach ($amounts as $amount) {
                        $total = $total->plus($amount);
                    }
                }
            }

            return new Opening(
                $anchor->id,
                (string) $qty->toScale(4),
                (string) $total->toScale(4, RoundingMode::HalfUp),
                (string) BigDecimal::of($anchor->unit_cost)->toScale(6, RoundingMode::HalfUp),
            );
        }

        return null;
    }

    /** Moves the replay will stream: the ones after the opening, or the item's whole history without one. */
    public function moveCount(Item $item, ?Opening $opening): int
    {
        return StockMove::query()->where('item_id', $item->id)
            ->when($opening !== null, fn (Builder $query) => $query->where('id', '>', $opening?->afterMoveId))
            ->count();
    }

    /**
     * @param  array<int, LocationType>  $locationTypes  location id => type
     * @param  array<int, list<BigDecimal>>  $revaluations  move id => amounts (this item), from revaluations()
     */
    public function replay(Item $item, string $fromDate, array $locationTypes, array $revaluations = [], ?Opening $opening = null): ItemReplay
    {
        $this->qty = BigDecimal::of($opening->qty ?? '0');
        $this->total = BigDecimal::of($opening->total ?? '0');
        $this->average = BigDecimal::of($opening->average ?? '0');

        $holding = $this->holding($locationTypes);
        $changes = [];
        $costs = [];
        $replayed = 0;
        $hasLaterOutbound = false;
        $lastDate = null;

        // Eloquent casts read the decimals as strings on every driver (SQLite hands back floats otherwise).
        $moves = fn (): Builder => StockMove::query()
            ->where('item_id', $item->id)
            ->when($opening !== null, fn (Builder $query) => $query->where('id', '>', $opening?->afterMoveId))
            ->select(['id', 'from_location_id', 'to_location_id', 'qty_base', 'unit_cost', 'total_cost', 'posted_at', 'reversal_of_id']);

        // Before the from-date nothing is recosted: POSTING order reproduces the posted state the window starts
        // from (as an Opening does). From the from-date on, DATE order.
        /** @return Generator<int, StockMove> */
        $stream = function () use ($moves, $fromDate): Generator {
            yield from $moves()->where('posted_at', '<', $fromDate)->orderBy('id')->lazy(1000);
            yield from $moves()->where('posted_at', '>=', $fromDate)->orderBy('posted_at')->orderBy('id')->lazy(1000);
        };

        foreach ($stream() as $move) {
            $date = $move->posted_at->toDateString();
            $inWindow = $date >= $fromDate;

            if ($inWindow) {
                $replayed++;
                $lastDate = $date;
            }

            $toHolds = isset($holding[$move->to_location_id]);

            if (isset($holding[$move->from_location_id]) !== $toHolds) {
                $inbound = $toHolds;
                $reversalOf = $move->reversal_of_id;
                $recost = ! $inbound && $reversalOf === null && $inWindow;
                [$unit, $total] = $reversalOf !== null && isset($costs[$reversalOf])
                    ? $this->applyCost($inbound, true, $move, ...$costs[$reversalOf])
                    : $this->apply($move, $inbound, $reversalOf !== null, $recost);

                if (! $inbound) {
                    $costs[$move->id] = [$unit, $total];
                }

                if (! $inbound && $reversalOf === null && $date > $fromDate) {
                    $hasLaterOutbound = true;
                }

                // Same sign for every change: what left stock, new − old (an inbound change counts negatively).
                $difference = $total->minus(BigDecimal::of($move->total_cost));
                $difference = $inbound ? $difference->negated() : $difference;

                if (($recost || $reversalOf !== null) && ! $difference->isZero()) {
                    $changes[] = [
                        'move_id' => $move->id,
                        'date' => $date,
                        'qty' => (string) BigDecimal::of($move->qty_base)->toScale(4),
                        'old_unit_cost' => (string) BigDecimal::of($move->unit_cost)->toScale(6, RoundingMode::HalfUp),
                        'new_unit_cost' => (string) $unit->toScale(6, RoundingMode::HalfUp),
                        'difference' => (string) $difference->toScale(4, RoundingMode::HalfUp),
                        'reversal_of' => $reversalOf,
                    ];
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
            return $this->applyCost($inbound, $reversal, $move, BigDecimal::of($move->unit_cost), BigDecimal::of($move->total_cost));
        }

        if ($this->qty->isEqualTo($qty)) {
            // The last units take the remaining value.
            $total = $this->total->toScale(4, RoundingMode::HalfUp);

            return $this->applyCost($inbound, $reversal, $move, $total->dividedBy($qty, 6, RoundingMode::HalfUp), $total);
        }

        $unit = $this->average->toScale(6, RoundingMode::HalfUp);

        return $this->applyCost($inbound, $reversal, $move, $unit, $qty->multipliedBy($unit)->toScale(4, RoundingMode::HalfUp));
    }

    /** @return array{0: BigDecimal, 1: BigDecimal} */
    private function applyCost(bool $inbound, bool $reversal, StockMove $move, BigDecimal $unit, BigDecimal $total): array
    {
        $this->revalue($inbound, $reversal, BigDecimal::of($move->qty_base), $unit, $total);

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
     * Value taken out of stock by PostingService's revaluation residuals on the item's moves up to the anchor
     * (positive = value removed), or null when a residual's accounts no longer match the item's inventory account
     * (the replay then starts at the first move instead).
     */
    private function residuals(Item $item, int $upToMoveId): ?BigDecimal
    {
        $inventory = $this->accounts->code($item, AccountRole::Inventory);
        $removed = BigDecimal::zero();
        $entries = InventoryJournalEntry::query()
            ->join('stock_moves', 'stock_moves.id', '=', 'inventory_journal_entries.stock_move_id')
            ->where('stock_moves.item_id', $item->id)
            ->where('stock_moves.id', '<=', $upToMoveId)
            ->where('inventory_journal_entries.memo', 'like', PostingService::RESIDUAL_MEMO.'%')
            ->get(['inventory_journal_entries.debit_account', 'inventory_journal_entries.credit_account', 'inventory_journal_entries.amount']);

        foreach ($entries as $entry) {
            $removed = match ($inventory) {
                $entry->credit_account => $removed->plus($entry->amount),
                $entry->debit_account => $removed->minus($entry->amount),
                default => null,
            };

            if ($removed === null) {
                return null;
            }
        }

        return $removed;
    }

    /**
     * SUM of a 4-dp decimal column: MySQL returns an exact string; SQLite returns a float (BigDecimal::of() would
     * truncate it), so that one is formatted back to 4 decimals first.
     *
     * @param  Builder<StockMove>  $query
     */
    private function sum(Builder $query, string $column): BigDecimal
    {
        $sum = $query->sum($column);

        return BigDecimal::of(is_float($sum) ? sprintf('%.4F', $sum) : (string) $sum);
    }

    /**
     * @param  array<int, LocationType>  $locationTypes
     * @return array<int, true> ids of the locations that hold stock
     */
    private function holding(array $locationTypes): array
    {
        $holding = [];

        foreach ($locationTypes as $id => $type) {
            if ($type->holdsStock()) {
                $holding[$id] = true;
            }
        }

        return $holding;
    }

    /**
     * @param  Builder<StockMove>  $query
     * @param  array<int, true>  $holding
     * @return Builder<StockMove>
     */
    private function inbound(Builder $query, array $holding): Builder
    {
        return $query->whereIn('to_location_id', array_keys($holding))->whereNotIn('from_location_id', array_keys($holding));
    }

    /**
     * @param  Builder<StockMove>  $query
     * @param  array<int, true>  $holding
     * @return Builder<StockMove>
     */
    private function outbound(Builder $query, array $holding): Builder
    {
        return $query->whereIn('from_location_id', array_keys($holding))->whereNotIn('to_location_id', array_keys($holding));
    }
}
