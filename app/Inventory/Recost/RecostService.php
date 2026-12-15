<?php

namespace App\Inventory\Recost;

use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Inventory\AccountResolver;
use App\Inventory\DocumentNumberer;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecostMode;
use App\Inventory\Enums\RecostStatus;
use App\Inventory\Enums\RecostTrigger;
use App\Inventory\Exceptions\InventoryException;
use App\Inventory\Exceptions\RecostException;
use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemValuation;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\RecostJob;
use App\Models\RecostJobItem;
use App\Models\RecostJobLine;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Recost jobs: create manual or automatic jobs, build / refresh previews, independently post valuation changes, or discard.
 *
 * The preview stores one line per recosted outbound move (and per reversal of one, unless the pair cancels out) with its correcting debit / credit accounts (from
 * AccountResolver and VarianceAccounts) and entry date, plus a rounding residual line per item so the lines add
 * up to the change of the item's stock value.
 *
 * Sign convention: line.difference = new − old cost that left stock, so the stock value moves by −difference.
 * A decrease (difference < 0) is Dr Inventory / Cr the move's counter account; an increase swaps the sides.
 */
class RecostService
{
    public const int MAX_ITEMS = 50;

    public const int MAX_MOVES = 20000;

    public const string TOO_MANY_MOVES = 'Too many moves after the from-date. Split the job.';

    public const string NOTHING_TO_RECOST = 'No later outbound moves; nothing to recost';

    public const string STANDARD_SKIPPED = 'Standard-cost item: it always moves at standard. Use a standard cost change instead.';

    public const string METHOD_SKIPPED = 'Only moving-average items are recosted.';

    public function __construct(
        private readonly AccountResolver $accounts,
        private readonly DocumentNumberer $numberer,
        private readonly RecostReplayer $replayer,
    ) {}

    /**
     * Create a manual job for the items and build its preview in the same request (RC-1 has no queue worker).
     *
     * @param  list<int>  $itemIds
     */
    public function createManual(User $maker, array $itemIds, CarbonImmutable $fromDate): RecostJob
    {
        $this->assertFromDate($fromDate);
        $company = Company::current();
        $items = Item::query()->where('company_id', $company->id)->whereIn('id', $itemIds)->orderBy('sku')->get();

        if ($items->isEmpty()) {
            throw new RecostException('Pick at least one item, or a category that has items.', 'item_ids');
        }

        try {
            $job = DB::transaction(function () use ($maker, $items, $fromDate, $company): RecostJob {
                $this->assertNoOpenJob($items);

                $job = new RecostJob;
                $job->company_id = $company->id;
                $job->number = $this->numberer->nextForPrefix(RecostJob::NUMBER_PREFIX, $company->id, (int) now()->year);
                $job->status = RecostStatus::Queued;
                $job->trigger = RecostTrigger::Manual;
                $job->from_date = $fromDate;
                $job->maker_id = $maker->id;
                $job->save();

                foreach ($items as $item) {
                    RecostJobItem::query()->create([
                        'job_id' => $job->id,
                        'item_id' => $item->id,
                        'from_date' => $fromDate->toDateString(),
                        'open' => true,
                        'open_item_key' => $item->id,
                    ]);
                }

                ActivityLogger::record('recost_job.created', $job, "Created recost job {$job->number} from {$fromDate->format('d M Y')} for {$items->count()} item(s).");

                return $job;
            }, attempts: 3);
        } catch (UniqueConstraintViolationException) {
            // Another job took one of the items between the check and the insert.
            $this->assertNoOpenJob($items);

            throw new RecostException('One of the items already has an open recost job. Reload the page and try again.', 'item_ids');
        }

        return $this->build($job);
    }

    /** Queue recost work affected by a back-dated stock posting; previews are built by the scheduled worker. */
    public function queueBackdated(StockDocument $document, User $maker): int
    {
        $fromDate = CarbonImmutable::parse($document->posting_date->toDateString());
        $settings = InventorySetting::current();

        if ($settings->recost_mode !== RecostMode::Queue || $fromDate->toDateString() >= CarbonImmutable::today()->toDateString()) {
            return 0;
        }

        try {
            $this->assertFromDate($fromDate);
        } catch (RecostException) {
            ActivityLogger::record('recost_job.outside_horizon', $document, "Back-dated posting {$document->number} is outside the configured recost horizon; use a manual inventory adjustment.");

            return 0;
        }

        $lineItemIds = $document->lines()->whereNotNull('item_id')->pluck('item_id')->map(fn ($id): int => (int) $id)->unique()->values()->all();
        $laterOutboundIds = StockMove::query()
            ->whereIn('item_id', $lineItemIds)
            ->where('document_id', '!=', $document->id)
            ->where('qty_base', '>', 0)
            ->whereHas('fromLocation', fn ($query) => $query->where('type', LocationType::Internal))
            ->whereHas('document', fn ($query) => $query->where('company_id', $document->company_id)->where('status', 'posted')->whereDate('posting_date', '>', $fromDate->toDateString()))
            ->distinct()
            ->pluck('item_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
        $items = Item::query()->where('company_id', $document->company_id)->whereIn('id', $laterOutboundIds)
            ->where('costing_method', CostingMethod::MovingAverage)->orderBy('sku')->get();

        if ($items->isEmpty()) {
            return 0;
        }

        return DB::transaction(function () use ($document, $maker, $items, $fromDate): int {
            $queued = 0;
            $openRows = RecostJobItem::query()->where('open', true)->whereIn('item_id', $items->modelKeys())->orderBy('item_id')->lockForUpdate()->get()->groupBy('job_id');
            $itemById = $items->keyBy('id');

            foreach ($openRows as $jobId => $rows) {
                $job = RecostJob::query()->whereKey($jobId)->lockForUpdate()->firstOrFail();
                $allRows = RecostJobItem::query()->where('job_id', $job->id)->where('open', true)->lockForUpdate()->get();
                $job->from_date = CarbonImmutable::parse(min($job->from_date->toDateString(), $fromDate->toDateString()));
                $job->trigger = RecostTrigger::Backdate;
                $job->trigger_document_id = $document->id;
                $job->status = RecostStatus::Queued;
                $job->move_watermark = null;
                $job->value_difference = null;
                $job->failure_message = null;
                $job->previewed_at = null;
                $job->save();
                $job->lines()->delete();

                foreach ($rows as $row) {
                    $row->from_date = CarbonImmutable::parse(min($row->from_date->toDateString(), $fromDate->toDateString()));
                    $row->save();
                }

                foreach ($items->whereIn('id', $rows->pluck('item_id')->all()) as $item) {
                    $itemById->forget($item->id);
                }

                if ($allRows->isNotEmpty()) {
                    ActivityLogger::record('recost_job.requeued', $job, "Re-queued {$job->number} after back-dated posting {$document->number}; the old preview was cleared.");
                    $queued++;
                }
            }

            foreach ($itemById->values()->chunk(self::MAX_ITEMS) as $chunk) {
                $job = new RecostJob;
                $job->company_id = $document->company_id;
                $job->number = $this->numberer->nextForPrefix(RecostJob::NUMBER_PREFIX, $document->company_id, (int) now()->year);
                $job->status = RecostStatus::Queued;
                $job->trigger = RecostTrigger::Backdate;
                $job->trigger_document_id = $document->id;
                $job->from_date = $fromDate;
                $job->maker_id = $maker->id;
                $job->save();

                foreach ($chunk as $item) {
                    RecostJobItem::query()->create([
                        'job_id' => $job->id,
                        'item_id' => $item->id,
                        'from_date' => $fromDate->toDateString(),
                        'open' => true,
                        'open_item_key' => $item->id,
                    ]);
                }

                ActivityLogger::record('recost_job.queued', $job, "Queued {$job->number} after back-dated posting {$document->number} for {$chunk->count()} item(s).");
                $queued++;
            }

            return $queued;
        }, attempts: 3);
    }

    /** Build queued manual and back-date previews; return the number processed. */
    public function processQueued(int $limit = 100): int
    {
        $jobs = RecostJob::query()->where('company_id', Company::current()->id)->where('status', RecostStatus::Queued)->orderBy('id')->limit(max(1, $limit))->get();

        foreach ($jobs as $job) {
            $this->build($job);
        }

        return $jobs->count();
    }

    /** Rebuild the lines and the move watermark of an open job. */
    public function refresh(RecostJob $job): RecostJob
    {
        if (! $job->status->isOpen()) {
            throw new RecostException("{$job->number} is {$this->statusWord($job)} and cannot be refreshed.", 'job');
        }

        // The horizon is checked again: a job left open for weeks must not reach further back than a new one.
        $this->assertFromDate(CarbonImmutable::parse($job->from_date->toDateString()));

        return $this->build($job);
    }

    /** Cancel an open job with a reason; it stays in the log and its items are released. */
    public function discard(RecostJob $job, User $user, string $reason): RecostJob
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw new RecostException('Enter a reason for discarding the job.', 'reason');
        }

        return DB::transaction(function () use ($job, $user, $reason): RecostJob {
            $locked = RecostJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if (! $locked->status->isOpen()) {
                throw new RecostException("{$locked->number} is {$this->statusWord($locked)} and cannot be discarded.", 'job');
            }

            $locked->status = RecostStatus::Cancelled;
            $locked->cancel_reason = mb_substr($reason, 0, 500);
            $locked->cancelled_by = $user->id;
            $locked->cancelled_at = now();
            $locked->save();

            RecostJobItem::query()->where('job_id', $locked->id)->update(['open' => false, 'open_item_key' => null]);

            ActivityLogger::record('recost_job.cancelled', $locked, "Discarded recost job {$locked->number}: {$locked->cancel_reason}");

            return $locked;
        }, attempts: 3);
    }

    /** Apply a reviewed preview once, updating moving-average valuation and creating pending GL entries. */
    public function post(RecostJob $job, User $reviewer): RecostJob
    {
        return DB::transaction(function () use ($job, $reviewer): RecostJob {
            $locked = RecostJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === RecostStatus::Posted) {
                return $locked;
            }

            if ($locked->status !== RecostStatus::Preview) {
                throw new RecostException("{$locked->number} must have a current preview before it can be posted.", 'job');
            }

            if ($locked->maker_id === $reviewer->id) {
                throw new RecostException('The person who built the preview cannot post it. Ask another authorized reviewer.', 'job');
            }

            $items = RecostJobItem::query()->where('job_id', $locked->id)->orderBy('item_id')->lockForUpdate()->get();
            $itemIds = $items->pluck('item_id')->map(fn ($id): int => (int) $id)->all();
            $watermark = StockMove::query()->whereIn('item_id', $itemIds)->max('id');

            if (($watermark === null ? null : (int) $watermark) !== $locked->move_watermark) {
                throw new RecostException('Stock moved after this preview was built. Refresh the preview and review it again.', 'job');
            }

            $balances = StockBalance::query()->whereIn('item_id', $itemIds)->orderBy('item_id')->orderBy('id')->lockForUpdate()->get()->groupBy('item_id');
            $valuations = ItemValuation::query()->whereIn('item_id', $itemIds)->orderBy('item_id')->lockForUpdate()->get()->keyBy('item_id');
            foreach ($items as $row) {
                $valuation = $valuations->get($row->item_id);
                $currentValue = BigDecimal::of($valuation === null ? '0' : $valuation->total_value)->toScale(4);
                $currentQty = BigDecimal::of($valuation === null ? '0' : $valuation->qty_on_hand)->toScale(4);

                if ($row->old_value === null || $row->qty_on_hand === null
                    || $currentValue->compareTo($row->old_value) !== 0
                    || $currentQty->compareTo($row->qty_on_hand) !== 0
                    || $row->new_value === null || $row->new_average === null) {
                    throw new RecostException('Valuation changed after this preview was built. Refresh the preview and review it again.', 'job');
                }

                $valuation ??= new ItemValuation(['company_id' => $locked->company_id, 'item_id' => $row->item_id]);
                $valuation->total_value = (string) BigDecimal::of($row->new_value)->toScale(4, RoundingMode::HalfUp);
                $valuation->average_cost = (string) BigDecimal::of($row->new_average)->toScale(6, RoundingMode::HalfUp);
                $valuation->save();

                $this->spreadBalances($balances->get($row->item_id, collect())->all(), BigDecimal::of($row->new_average), BigDecimal::of($row->new_value));
                Item::query()->whereKey($row->item_id)->update(['average_cost' => $valuation->average_cost]);
            }

            foreach ($locked->lines()->orderBy('id')->get() as $line) {
                $difference = BigDecimal::of($line->difference);

                if ($difference->isZero()) {
                    continue;
                }

                InventoryJournalEntry::query()->create([
                    'company_id' => $locked->company_id,
                    'stock_move_id' => $line->stock_move_id,
                    'production_order_id' => $line->production_order_id,
                    'source_type' => $locked->getMorphClass(),
                    'source_id' => $locked->id,
                    'entry_date' => $line->entry_date,
                    'debit_account' => $line->debit_account,
                    'credit_account' => $line->credit_account,
                    'amount' => (string) $difference->abs()->toScale(4),
                    'memo' => "Recost {$locked->number} · item {$line->item_id}",
                    'status' => JournalStatus::Pending,
                ]);
            }

            RecostJobItem::query()->where('job_id', $locked->id)->update(['open' => false, 'open_item_key' => null]);
            $locked->status = RecostStatus::Posted;
            $locked->posted_by = $reviewer->id;
            $locked->posted_at = now();
            $locked->idempotency_key = 'recost-job-'.$locked->id;
            $locked->save();

            ActivityLogger::record('recost_job.posted', $locked, "Posted recost job {$locked->number} after independent review.");

            return $locked;
        }, attempts: 3);
    }

    /** @param array<array-key, StockBalance> $balances */
    private function spreadBalances(array $balances, BigDecimal $average, BigDecimal $target): void
    {
        $stocked = array_values(array_filter($balances, fn (StockBalance $balance): bool => ! BigDecimal::of($balance->qty_on_hand)->isZero()));
        $remaining = $target;

        foreach ($stocked as $index => $balance) {
            $value = $index === count($stocked) - 1
                ? $remaining
                : BigDecimal::of($balance->qty_on_hand)->multipliedBy($average)->toScale(4, RoundingMode::HalfUp);
            $remaining = $remaining->minus($value);
            $balance->value = (string) $value->toScale(4, RoundingMode::HalfUp);
            $balance->save();
        }
    }

    /**
     * Build the preview. Any failure leaves the job Failed with a plain message and no lines.
     */
    public function build(RecostJob $job): RecostJob
    {
        try {
            DB::transaction(fn () => $this->buildPreview($job), attempts: 3);
        } catch (Throwable $exception) {
            if (! $exception instanceof InventoryException) {
                report($exception);
            }

            $message = $exception instanceof InventoryException
                ? $exception->getMessage()
                : 'The preview could not be built because of an unexpected error. Refresh the preview to try again.';

            DB::transaction(function () use ($job, $message): void {
                $locked = RecostJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

                if ($locked->status->isOpen()) {
                    RecostJobLine::query()->where('job_id', $locked->id)->delete();
                    $locked->status = RecostStatus::Failed;
                    $locked->failure_message = mb_substr($message, 0, 500);
                    $locked->value_difference = null;
                    $locked->save();
                }
            });
        }

        return $job->refresh();
    }

    public function assertFromDate(CarbonImmutable $fromDate): void
    {
        $today = CarbonImmutable::today();
        $horizon = min(InventorySetting::RECOST_HORIZON_MAX, max(1, InventorySetting::current()->recost_horizon_days));
        $earliest = $today->subDays($horizon);

        if ($fromDate->toDateString() > $today->toDateString()) {
            throw new RecostException('The from-date cannot be in the future.', 'from_date');
        }

        if ($fromDate->toDateString() < $earliest->toDateString()) {
            throw new RecostException(
                "The from-date can be at most {$horizon} days back (on or after {$earliest->format('d M Y')}). For an older correction, post a manual adjustment instead.",
                'from_date',
            );
        }
    }

    private function buildPreview(RecostJob $job): void
    {
        $job = RecostJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();

        if (! $job->status->isOpen()) {
            throw new RecostException("{$job->number} is {$this->statusWord($job)} and cannot be refreshed.", 'job');
        }

        /** @var Collection<int, RecostJobItem> $jobItems */
        $jobItems = $job->items()->with('item')->orderBy('id')->get();
        $itemIds = array_values($jobItems->map(fn (RecostJobItem $jobItem): int => $jobItem->item_id)->all());
        $from = $job->from_date->toDateString();

        if (count($itemIds) > $this->limit('max_items', self::MAX_ITEMS)) {
            throw new RecostException('Too many items: at most '.$this->limit('max_items', self::MAX_ITEMS).' per job. Split the job.', 'job');
        }

        $locationTypes = [];

        foreach (Location::query()->where('company_id', $job->company_id)->get(['id', 'type']) as $location) {
            $locationTypes[$location->id] = $location->type;
        }

        // Count exactly the moves the replays will stream (after each item's opening), so the cap bounds the work.
        $revaluations = $this->replayer->revaluations($job->company_id, $itemIds);
        $openings = [];
        $moves = 0;

        foreach ($jobItems as $jobItem) {
            $item = $jobItem->item;

            if ($item !== null && $item->costing_method === CostingMethod::MovingAverage) {
                $openings[$item->id] = $this->replayer->opening($item, $from, $locationTypes, $revaluations[$item->id] ?? []);
                $moves += $this->replayer->moveCount($item, $openings[$item->id]);
            }
        }

        if ($moves > $this->limit('max_moves', self::MAX_MOVES)) {
            throw new RecostException(self::TOO_MANY_MOVES, 'job');
        }

        $watermark = StockMove::query()->whereIn('item_id', $itemIds)->max('id');
        RecostJobLine::query()->where('job_id', $job->id)->delete();

        $frozen = InventorySetting::current()->stock_frozen_until;
        $frozenUntil = $frozen === null ? null : CarbonImmutable::parse($frozen->toDateString());
        $difference = BigDecimal::zero();

        foreach ($jobItems as $jobItem) {
            $replay = fn (Item $item): ItemReplay => $this->replayer->replay($item, $from, $locationTypes, $revaluations[$item->id] ?? [], $openings[$item->id] ?? null);
            $difference = $difference->plus($this->buildItem($job, $jobItem, $from, $frozenUntil, $replay));
        }

        $job->status = RecostStatus::Preview;
        $job->move_watermark = is_numeric($watermark) ? (int) $watermark : null;
        $job->value_difference = (string) $difference->toScale(4);
        $job->failure_message = null;
        $job->previewed_at = now();
        $job->save();
    }

    /**
     * @param  callable(Item): ItemReplay  $replayer
     * @return BigDecimal new − old stock value of the item
     */
    private function buildItem(RecostJob $job, RecostJobItem $jobItem, string $from, ?CarbonImmutable $frozenUntil, callable $replayer): BigDecimal
    {
        $item = $jobItem->item ?? Item::query()->findOrFail($jobItem->item_id);
        $valuation = ItemValuation::query()->where('item_id', $item->id)->first();
        $oldValue = BigDecimal::of($valuation->total_value ?? '0');
        $oldAverage = $valuation->average_cost ?? '0';

        $jobItem->fill([
            'from_date' => $from,
            'qty_on_hand' => $valuation->qty_on_hand ?? '0',
            'old_average' => $oldAverage,
            'old_value' => (string) $oldValue->toScale(4),
            'new_average' => $oldAverage,
            'new_value' => (string) $oldValue->toScale(4),
            'moves_replayed' => 0,
            'skip_reason' => null,
        ]);

        if ($item->costing_method !== CostingMethod::MovingAverage) {
            $jobItem->skip_reason = $item->costing_method === CostingMethod::Standard ? self::STANDARD_SKIPPED : self::METHOD_SKIPPED;
            $jobItem->save();

            return BigDecimal::zero();
        }

        $replay = $replayer($item);
        $jobItem->moves_replayed = $replay->movesReplayed;

        if (! $replay->hasLaterOutbound) {
            $jobItem->skip_reason = self::NOTHING_TO_RECOST;
            $jobItem->save();

            return BigDecimal::zero();
        }

        $newValue = BigDecimal::of($replay->value);
        $jobItem->new_average = $replay->average;
        $jobItem->new_value = $replay->value;
        $jobItem->save();

        $changes = $this->withoutCancelledReversals($replay->changes, $frozenUntil);
        $moves = StockMove::query()->with(['document.reasonCode'])->whereIn('id', array_column($changes, 'move_id'))->get()->keyBy('id');
        $documents = [];

        foreach ($moves as $move) {
            if ($move->document !== null) {
                $documents[] = $move->document;
            }
        }

        $orders = $this->productionOrders($documents);
        $inventory = $this->accounts->code($item, AccountRole::Inventory);
        $linesTotal = BigDecimal::zero();

        foreach ($changes as $change) {
            $document = $moves->get($change['move_id'])?->document;
            $order = $document !== null && $document->source_type === (new ProductionOrder)->getMorphClass() ? ($orders[(int) $document->source_id] ?? null) : null;
            $amount = BigDecimal::of($change['difference']);
            $counter = $this->counterAccount($item, $document, $order);
            [$debit, $credit] = $amount->isNegative() ? [$inventory, $counter] : [$counter, $inventory];

            $this->line($job, $item, $change['move_id'], $change['date'], $change['qty'], $change['old_unit_cost'], $change['new_unit_cost'], $amount, $debit, $credit, $order?->id, $frozenUntil);
            $linesTotal = $linesTotal->plus($amount);
        }

        // What the move lines do not explain (rounding, re-costed short stock) so the lines add up to the change
        // of the stock value: stock moves by −difference, so the residual line carries −(Δvalue + Σ differences).
        $residual = $newValue->minus($oldValue)->plus($linesTotal)->negated();

        if (! $residual->isZero()) {
            $adjustment = $this->accounts->code($item, AccountRole::Adjustment);
            [$debit, $credit] = $residual->isNegative() ? [$inventory, $adjustment] : [$adjustment, $inventory];
            $this->line($job, $item, null, $replay->lastDate ?? $from, '0', '0', '0', $residual, $debit, $credit, null, $frozenUntil);
        }

        return $newValue->minus($oldValue);
    }

    /**
     * A reversed issue and its reversal get offsetting changes (the reversal copies the original's replayed cost).
     * When both corrections land on the same entry month they cancel out in the books, so neither gets a line.
     *
     * @param  list<array{move_id: int, date: string, qty: string, old_unit_cost: string, new_unit_cost: string, difference: string, reversal_of: int|null}>  $changes
     * @return list<array{move_id: int, date: string, qty: string, old_unit_cost: string, new_unit_cost: string, difference: string, reversal_of: int|null}>
     */
    private function withoutCancelledReversals(array $changes, ?CarbonImmutable $frozenUntil): array
    {
        $byMove = array_column($changes, null, 'move_id');
        $drop = [];

        foreach ($changes as $change) {
            $original = $change['reversal_of'] === null ? null : ($byMove[$change['reversal_of']] ?? null);

            if ($original !== null
                && BigDecimal::of($original['difference'])->plus($change['difference'])->isZero()
                && substr($this->entryDate($original['date'], $frozenUntil), 0, 7) === substr($this->entryDate($change['date'], $frozenUntil), 0, 7)) {
                $drop[$original['move_id']] = true;
                $drop[$change['move_id']] = true;
            }
        }

        return array_values(array_filter($changes, fn (array $change): bool => ! isset($drop[$change['move_id']])));
    }

    /** Frozen days are never touched: their share is dated the first open day after the freeze. */
    private function entryDate(string $date, ?CarbonImmutable $frozenUntil): string
    {
        return $frozenUntil !== null && $date <= $frozenUntil->toDateString() ? $frozenUntil->addDay()->toDateString() : $date;
    }

    private function line(
        RecostJob $job,
        Item $item,
        ?int $moveId,
        string $date,
        string $qty,
        string $oldUnit,
        string $newUnit,
        BigDecimal $difference,
        string $debit,
        string $credit,
        ?int $orderId,
        ?CarbonImmutable $frozenUntil,
    ): void {
        RecostJobLine::query()->create([
            'job_id' => $job->id,
            'item_id' => $item->id,
            'stock_move_id' => $moveId,
            'move_date' => $date,
            'qty' => $qty,
            'old_unit_cost' => $oldUnit,
            'new_unit_cost' => $newUnit,
            'difference' => (string) $difference->toScale(4),
            'debit_account' => $debit,
            'credit_account' => $credit,
            'entry_date' => $this->entryDate($date, $frozenUntil),
            'frozen' => $frozenUntil !== null && $date <= $frozenUntil->toDateString(),
            'production_order_id' => $orderId,
        ]);
    }

    /**
     * Where the move's cost went when it was posted (PostingService::journal), and so where the correction goes.
     * Issues to a closed production order go to its variance account instead of WIP (the order is not reopened).
     */
    private function counterAccount(Item $item, ?StockDocument $document, ?ProductionOrder $order): string
    {
        $type = $document?->doc_type;
        $reasonCode = $document?->reasonCode;
        $reason = $reasonCode === null ? null : app(ChartResolver::class)
            ->find(ChartBootstrapper::reasonRole($reasonCode->affects->value), $item->category, $reasonCode->id)?->code();

        return match (true) {
            $type === DocumentType::VendorReturn => VarianceAccounts::code(VarianceAccounts::PPV),
            $type === DocumentType::Delivery => $this->accounts->code($item, AccountRole::Cogs),
            $type === DocumentType::Scrap => $reason ?? $this->accounts->code($item, AccountRole::Loss),
            in_array($type, [DocumentType::ProductionIssue, DocumentType::ProductionOutput, DocumentType::ProductionReturn], true) => $this->productionAccount($item, $order),
            default => $reason ?? $this->accounts->code($item, AccountRole::Adjustment),
        };
    }

    private function productionAccount(Item $item, ?ProductionOrder $order): string
    {
        if ($order !== null && $order->status === ProductionOrderStatus::Closed) {
            return VarianceAccounts::code($order->item?->costing_method === CostingMethod::Standard
                ? VarianceAccounts::MATERIAL_USAGE
                : VarianceAccounts::PRODUCTION_VARIANCE);
        }

        return $this->accounts->code($item, AccountRole::Wip);
    }

    /**
     * @param  list<StockDocument>  $documents
     * @return array<int, ProductionOrder>
     */
    private function productionOrders(array $documents): array
    {
        $morph = (new ProductionOrder)->getMorphClass();
        $ids = [];

        foreach ($documents as $document) {
            if ($document->source_type === $morph && $document->source_id !== null) {
                $ids[] = $document->source_id;
            }
        }

        return $ids === [] ? [] : ProductionOrder::query()->with('item')->whereIn('id', array_unique($ids))->get()->keyBy('id')->all();
    }

    /** @param  Collection<int, Item>  $items */
    private function assertNoOpenJob(Collection $items): void
    {
        $open = RecostJobItem::query()->with('job')->where('open', true)->whereIn('item_id', $items->pluck('id')->all())->orderBy('id')->first();

        if ($open !== null) {
            $sku = $items->firstWhere('id', $open->item_id)->sku ?? '';
            $number = $open->job->number ?? '';

            throw new RecostException("{$sku} already has an open recost job ({$number}). Refresh or discard that job first.", 'item_ids');
        }
    }

    private function limit(string $key, int $default): int
    {
        $value = config("inventory.recost.{$key}");

        return is_int($value) && $value > 0 ? $value : $default;
    }

    private function statusWord(RecostJob $job): string
    {
        return strtolower($job->status->label());
    }
}
