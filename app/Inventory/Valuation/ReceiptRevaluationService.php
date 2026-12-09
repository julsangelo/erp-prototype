<?php

namespace App\Inventory\Valuation;

use App\Accounting\ChartResolver;
use App\Inventory\AccountResolver;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\PostingAction;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Format;
use App\Inventory\PostingService;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemValuation;
use App\Models\PostingRequest;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Revalues posted receipt lines after the fact: landed cost (freight, duties) and supplier-invoice price
 * differences, called by the Purchasing module. No stock moves are written.
 *
 * Per receipt line the amount is split by what is left of that receipt's cost layer:
 * - on-hand share (the receipt's cost layer left, plus units that came back) → inventory value (cost layer unit cost, item_valuations, stock_balances; moving average items),
 * - consumed share → where the item's outbound moves since the receipt went, proportionally:
 *   production → WIP, customer → COGS, scrap → inventory loss, adjustment → inventory adjustment.
 * Standard cost items keep their standard: the whole amount goes to purchase price variance (5180).
 *
 * The caller checks permissions (inventory.costs.view) and chooses the credit account (accrued import costs / AP
 * for landed cost, GRNI for invoice price differences).
 *
 * @phpstan-import-type RevaluationLine from RevaluationResult
 *
 * An allocation is {stock_document_line_id: posted receipt line id, amount: decimal string, may be negative}.
 *
 * @phpstan-type Allocation array<string, mixed>
 */
class ReceiptRevaluationService
{
    /** Consumption destinations in split order: location type => [account role, result bucket]. */
    private const array DESTINATIONS = [
        'production' => [AccountRole::Wip, 'to_wip'],
        'customer' => [AccountRole::Cogs, 'to_cogs'],
        'scrap' => [AccountRole::Loss, 'to_other'],
        'adjustment' => [AccountRole::Adjustment, 'to_other'],
    ];

    public function __construct(
        private readonly AccountResolver $accounts,
        private readonly PostingService $posting,
    ) {}

    /**
     * Where each allocation would go, without writing anything.
     *
     * @param  list<Allocation>  $allocations
     * @return list<RevaluationLine>
     */
    public function preview(array $allocations): array
    {
        return array_map(fn (array $plan): array => $plan['row'], $this->plan($allocations, false));
    }

    /**
     * Post the revaluation in one transaction. Idempotent per key (a replay returns the stored result).
     *
     * @param  list<Allocation>  $allocations
     */
    public function post(
        array $allocations,
        string $creditAccount,
        string $sourceType,
        int $sourceId,
        CarbonImmutable $date,
        User $by,
        string $idempotencyKey,
    ): RevaluationResult {
        $key = trim($idempotencyKey);
        $creditAccount = trim($creditAccount);

        if ($key === '') {
            throw new DocumentStateException('The request has no idempotency key. Reload the page and try again.', 'idempotency_key');
        }

        if ($creditAccount === '' || mb_strlen($creditAccount) > 30) {
            throw new StockRuleException('Enter the account to credit (up to 30 characters).', 'credit_account');
        }

        $fingerprint = $this->fingerprint($allocations, $creditAccount, $date);

        return DB::transaction(function () use ($allocations, $creditAccount, $sourceType, $sourceId, $date, $by, $key, $fingerprint): RevaluationResult {
            if (($replay = $this->replay($key, $sourceType, $sourceId, $fingerprint)) !== null) {
                return $replay;
            }

            $this->posting->assertPostingDate($date, $by, InventorySetting::current());
            $plans = $this->plan($allocations, true);
            $entryIds = [];
            $total = BigDecimal::zero();

            foreach ($plans as $index => $plan) {
                $row = $plan['row'];

                if (CarbonImmutable::parse($plan['receipt_date'])->toDateString() > $date->toDateString()) {
                    throw new PostingDateException("The revaluation date is before receipt {$row['document_number']}.", 'date');
                }

                $this->applyToStock($plan, "allocations.{$index}.amount");
                $memo = "Revaluation {$row['document_number']} {$row['sku']}";

                foreach ($plan['postings'] as [$account, $amount]) {
                    $entryIds[] = $this->writeJournal($plan['company_id'], $account, $creditAccount, $amount, $date, $memo, $sourceType, $sourceId);
                }

                $total = $total->plus($row['amount']);
            }

            $result = new RevaluationResult(
                array_map(fn (array $plan): array => $plan['row'], $plans),
                (string) $total->toScale(4),
                array_values(array_filter($entryIds)),
                $creditAccount,
                $sourceType,
                $sourceId,
            );

            PostingRequest::query()->create([
                'idempotency_key' => $key,
                'stock_document_id' => null,
                'action' => PostingAction::Revalue,
                'result_document_id' => null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'result' => [...$result->toArray(), 'fingerprint' => $fingerprint],
                'user_id' => $by->id,
            ]);

            ActivityLogger::record('inventory.revalued', null, 'Revalued '.count($plans).' receipt line(s) by '.Format::money($total)." (credit {$creditAccount}).", [
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'posted_by' => $by->id,
                'lines' => array_map(fn (array $plan): array => [
                    'line_id' => $plan['row']['line_id'],
                    'document_number' => $plan['row']['document_number'],
                    'amount' => $plan['row']['amount'],
                ], $plans),
            ]);

            return $result;
        }, attempts: 3);
    }

    /**
     * Same key, same request: the merged amounts per receipt line, the credit account and the date.
     *
     * @param  list<Allocation>  $allocations
     */
    private function fingerprint(array $allocations, string $creditAccount, CarbonImmutable $date): string
    {
        $amounts = array_map(fn (BigDecimal $amount): string => (string) $amount, $this->mergedAllocations($allocations));
        ksort($amounts);

        return hash('sha256', (string) json_encode([$amounts, $creditAccount, $date->toDateString()]));
    }

    private function replay(string $key, string $sourceType, int $sourceId, string $fingerprint): ?RevaluationResult
    {
        $request = PostingRequest::query()->where('idempotency_key', $key)->lockForUpdate()->first();

        if ($request === null) {
            return null;
        }

        if ($request->action !== PostingAction::Revalue || $request->source_type !== $sourceType || $request->source_id !== $sourceId) {
            throw new DocumentStateException('This request was already used for another action. Reload the page and try again.', 'idempotency_key');
        }

        $stored = $request->result['fingerprint'] ?? null;

        if (is_string($stored) && ! hash_equals($stored, $fingerprint)) {
            throw new DocumentStateException('This request key was already used with different amounts, account or date. Reload the page and try again.', 'idempotency_key');
        }

        return RevaluationResult::fromStored($request->result ?? []);
    }

    /**
     * @param  list<Allocation>  $allocations
     * @return list<array{
     *     row: RevaluationLine,
     *     company_id: int,
     *     item: Item,
     *     receipt_date: string,
     *     lot_id: int|null,
     *     layers: Collection<int, CostLayer>,
     *     valuation: ItemValuation|null,
     *     balances: list<StockBalance>,
     *     inventory: BigDecimal,
     *     postings: list<array{0: string, 1: BigDecimal}>
     * }>
     */
    private function plan(array $allocations, bool $lock): array
    {
        $amounts = $this->mergedAllocations($allocations);
        $lines = StockDocumentLine::query()
            ->with(['document', 'item.baseUom'])
            ->whereIn('id', array_keys($amounts))
            ->get()
            ->keyBy('id');
        $positions = array_flip(array_keys($amounts));

        foreach (array_keys($amounts) as $lineId) {
            $this->assertReceiptLine($lines->get($lineId), $positions[$lineId]);
        }

        $itemIds = array_values(array_unique(array_map('intval', $lines->pluck('item_id')->all())));
        sort($itemIds);
        [$valuations, $balances] = $lock ? $this->lockStock($itemIds) : [
            ItemValuation::query()->whereIn('item_id', $itemIds)->get()->keyBy('item_id')->all(),
            [],
        ];
        $plans = [];

        foreach ($amounts as $lineId => $amount) {
            /** @var StockDocumentLine $line */
            $line = $lines->get($lineId);
            /** @var Item $item */
            $item = $line->item;
            $plans[] = $this->planLine($line, $item, $amount, $valuations[$item->id] ?? null, $balances[$item->id] ?? [], $lock);
        }

        return $plans;
    }

    /**
     * @param  list<Allocation>  $allocations
     * @return array<int, BigDecimal> line id => amount (4 dp), first-seen order, duplicates summed
     */
    private function mergedAllocations(array $allocations): array
    {
        if ($allocations === []) {
            throw new StockRuleException('Choose at least one receipt line to revalue.', 'allocations');
        }

        $amounts = [];

        foreach ($allocations as $index => $allocation) {
            $lineId = $allocation['stock_document_line_id'] ?? null;
            $raw = is_string($allocation['amount'] ?? null) || is_int($allocation['amount'] ?? null) ? trim((string) $allocation['amount']) : '';

            if (! is_numeric($lineId) || (int) $lineId <= 0) {
                throw new StockRuleException('Choose a receipt line.', "allocations.{$index}.stock_document_line_id");
            }

            if (! is_numeric($raw)) {
                throw new StockRuleException('Enter the amount as a number.', "allocations.{$index}.amount");
            }

            $lineId = (int) $lineId;
            $amounts[$lineId] = ($amounts[$lineId] ?? BigDecimal::zero())->plus(BigDecimal::of($raw)->toScale(4, RoundingMode::HalfUp));
        }

        return $amounts;
    }

    private function assertReceiptLine(?StockDocumentLine $line, int $index): void
    {
        $field = "allocations.{$index}.stock_document_line_id";
        $document = $line?->document;

        if ($line === null || $document === null || $line->item === null || $document->doc_type !== DocumentType::Receipt) {
            throw new StockRuleException('Only lines of posted goods receipts can be revalued.', $field);
        }

        if ($document->status !== DocumentStatus::Posted || $document->reversal_of_id !== null) {
            throw new StockRuleException("{$document->number} is not a posted receipt.", $field);
        }

        if ($document->reversed_by_id !== null) {
            throw new StockRuleException("{$document->number} was reversed and cannot be revalued.", $field);
        }
    }

    /**
     * Lock item_valuations (by item_id), then every stock_balances row of those items (by item, location, lot) –
     * the same order PostingService uses.
     *
     * @param  list<int>  $itemIds
     * @return array{0: array<int, ItemValuation>, 1: array<int, list<StockBalance>>}
     */
    private function lockStock(array $itemIds): array
    {
        $valuations = [];

        foreach (ItemValuation::query()->whereIn('item_id', $itemIds)->orderBy('item_id')->lockForUpdate()->get() as $valuation) {
            $valuations[$valuation->item_id] = $valuation;
        }

        $balances = [];

        foreach (StockBalance::query()
            ->whereIn('item_id', $itemIds)
            ->orderBy('item_id')
            ->orderBy('location_id')
            ->orderBy('lot_key')
            ->lockForUpdate()
            ->get() as $balance) {
            $balances[$balance->item_id][] = $balance;
        }

        return [$valuations, $balances];
    }

    /**
     * @param  list<StockBalance>  $balances
     * @return array{
     *     row: RevaluationLine,
     *     company_id: int,
     *     item: Item,
     *     receipt_date: string,
     *     lot_id: int|null,
     *     layers: Collection<int, CostLayer>,
     *     valuation: ItemValuation|null,
     *     balances: list<StockBalance>,
     *     inventory: BigDecimal,
     *     postings: list<array{0: string, 1: BigDecimal}>
     * }
     */
    private function planLine(StockDocumentLine $line, Item $item, BigDecimal $amount, ?ItemValuation $valuation, array $balances, bool $lock): array
    {
        /** @var StockDocument $document */
        $document = $line->document;
        $moves = StockMove::query()
            ->where('document_line_id', $line->id)
            ->whereNull('reversal_of_id')
            ->orderBy('id')
            ->get();
        $received = BigDecimal::zero();

        foreach ($moves as $move) {
            $received = $received->plus($move->qty_base);
        }

        $firstMove = $moves->first();

        if ($firstMove === null || $received->isZero()) {
            throw new StockRuleException("Receipt line {$document->number} / {$line->line_no} has no posted quantity.", 'allocations');
        }

        $layers = CostLayer::query()
            ->whereIn('stock_move_id', $moves->pluck('id'))
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
        $layerLeft = BigDecimal::zero();

        foreach ($layers as $layer) {
            $layerLeft = $layerLeft->plus($layer->qty_remaining);
        }

        // Units taken from this receipt's layer that later came back (returns, reversed deliveries) sit in newer
        // layers, so they still count as on hand: consumed = layer consumption capped by the net outbound since.
        $weights = $this->consumptionWeights($item->id, $firstMove->id);
        $netOut = array_reduce($weights, fn (BigDecimal $sum, BigDecimal $qty): BigDecimal => $sum->plus($qty), BigDecimal::zero());
        $layerUsed = $received->minus(BigDecimal::min($layerLeft, $received));
        $consumed = BigDecimal::min($layerUsed, $netOut);
        $itemQty = BigDecimal::of($valuation->qty_on_hand ?? '0');
        $onHand = BigDecimal::max(BigDecimal::zero(), BigDecimal::min($received->minus($consumed), $itemQty));
        $consumed = $received->minus($onHand);
        $oldUnit = BigDecimal::of($layers->first()->unit_cost ?? $firstMove->unit_cost)->toScale(6, RoundingMode::HalfUp);
        $standard = $item->costing_method === CostingMethod::Standard;
        $buckets = ['to_inventory' => BigDecimal::zero(), 'to_wip' => BigDecimal::zero(), 'to_cogs' => BigDecimal::zero(), 'to_other' => BigDecimal::zero()];
        $postings = [];
        $other = [];

        if ($standard) {
            // Standard cost items stay at standard: the whole difference is purchase price variance.
            $ppv = VarianceAccounts::code(VarianceAccounts::PPV);
            $buckets['to_other'] = $amount;
            $other[$ppv] = $amount;
            $postings[] = [$ppv, $amount];
            $newUnit = $oldUnit;
        } else {
            $inventory = $amount->multipliedBy($onHand)->dividedBy($received, 4, RoundingMode::HalfUp);
            $buckets['to_inventory'] = $inventory;

            // Per-warehouse accounts: the stock still on hand is revalued in the warehouses that hold it.
            foreach (app(ChartResolver::class)->inventorySplit($item, $inventory, $balances) as $posting) {
                $postings[] = $posting;
            }

            foreach ($this->splitConsumed($weights, $netOut, $amount->minus($inventory)) as [$role, $bucket, $share]) {
                $account = $this->accounts->code($item, $role);
                $buckets[$bucket] = $buckets[$bucket]->plus($share);
                $postings[] = [$account, $share];

                if ($bucket === 'to_other') {
                    $other[$account] = ($other[$account] ?? BigDecimal::zero())->plus($share);
                }
            }

            $newUnit = $oldUnit->plus($amount->dividedBy($received, 6, RoundingMode::HalfUp));

            if ($newUnit->isNegative() && $onHand->isPositive()) {
                throw new StockRuleException("The amount would make the unit cost of {$item->sku} on {$document->number} negative.", 'allocations');
            }
        }

        $raw4 = fn (BigDecimal $value): string => (string) $value->toScale(4, RoundingMode::HalfUp);

        return [
            'row' => [
                'line_id' => $line->id,
                'document_number' => $document->number,
                'item_id' => $item->id,
                'sku' => $item->sku,
                'costing_method' => $item->costing_method->value,
                'amount' => $raw4($amount),
                'received_qty' => $raw4($received),
                'on_hand_qty' => $raw4($onHand),
                'consumed_qty' => $raw4($consumed),
                'to_inventory' => $raw4($buckets['to_inventory']),
                'to_wip' => $raw4($buckets['to_wip']),
                'to_cogs' => $raw4($buckets['to_cogs']),
                'to_other' => $raw4($buckets['to_other']),
                'other_accounts' => array_map($raw4, $other),
                'old_unit_cost' => (string) $oldUnit,
                'new_unit_cost' => (string) $newUnit->toScale(6, RoundingMode::HalfUp),
            ],
            'company_id' => $document->company_id,
            'item' => $item,
            'receipt_date' => $document->posting_date->toDateString(),
            'lot_id' => $firstMove->lot_id,
            'layers' => $layers,
            'valuation' => $valuation,
            'balances' => $balances,
            'inventory' => $buckets['to_inventory'],
            'postings' => array_values(array_filter($postings, fn (array $posting): bool => ! $posting[1]->isZero())),
        ];
    }

    /**
     * Split the consumed share by where the item went after the receipt (net of returns and reversals).
     * Without any outbound history (stock short of the layer) the share goes to inventory adjustment.
     *
     * @param  array<string, BigDecimal>  $weights
     * @return list<array{0: AccountRole, 1: string, 2: BigDecimal}>
     */
    private function splitConsumed(array $weights, BigDecimal $total, BigDecimal $amount): array
    {
        if ($amount->isZero()) {
            return [];
        }

        if (! $total->isPositive()) {
            return [[AccountRole::Adjustment, 'to_other', $amount]];
        }

        $shares = [];
        $left = $amount;
        $types = array_keys($weights);
        $last = end($types);

        foreach ($weights as $type => $qty) {
            $share = $type === $last ? $left : $amount->multipliedBy($qty)->dividedBy($total, 4, RoundingMode::HalfUp);
            $left = $left->minus($share);
            [$role, $bucket] = self::DESTINATIONS[$type];
            $shares[] = [$role, $bucket, $share];
        }

        return $shares;
    }

    /**
     * Net outbound qty per destination type since the receipt move: moves out of stock to production, customer,
     * scrap and adjustment, minus their returns (production returns and reversals coming back).
     *
     * @return array<string, BigDecimal> location type => qty (positive only, in DESTINATIONS order)
     */
    private function consumptionWeights(int $itemId, int $afterMoveId): array
    {
        $holding = LocationType::holdingValues();
        $types = array_keys(self::DESTINATIONS);
        $base = fn () => DB::table('stock_moves as m')
            ->join('locations as lf', 'lf.id', '=', 'm.from_location_id')
            ->join('locations as lt', 'lt.id', '=', 'm.to_location_id')
            ->join('stock_documents as d', 'd.id', '=', 'm.document_id')
            ->where('m.item_id', $itemId)
            ->where('m.id', '>', $afterMoveId);

        $out = $base()
            ->whereIn('lf.type', $holding)
            ->whereIn('lt.type', $types)
            ->whereNull('m.reversal_of_id')
            ->groupBy('lt.type')
            ->selectRaw('lt.type as type, sum(m.qty_base) as qty')
            ->pluck('qty', 'type');
        $back = $base()
            ->whereIn('lf.type', $types)
            ->whereIn('lt.type', $holding)
            ->where(fn ($query) => $query->whereNotNull('m.reversal_of_id')->orWhere('d.doc_type', DocumentType::ProductionReturn->value))
            ->groupBy('lf.type')
            ->selectRaw('lf.type as type, sum(m.qty_base) as qty')
            ->pluck('qty', 'type');
        $weights = [];

        foreach ($types as $type) {
            $net = BigDecimal::of((string) ($out[$type] ?? '0'))->minus((string) ($back[$type] ?? '0'));

            if ($net->isPositive()) {
                $weights[$type] = $net;
            }
        }

        return $weights;
    }

    /**
     * On-hand share: raise the receipt's cost layer, the item's valuation and its balances (spread by qty).
     *
     * @param  array{item: Item, row: RevaluationLine, lot_id: int|null, layers: Collection<int, CostLayer>, valuation: ItemValuation|null, balances: list<StockBalance>, inventory: BigDecimal}  $plan
     */
    private function applyToStock(array $plan, string $field): void
    {
        $inventory = $plan['inventory'];
        $item = $plan['item'];

        if ($item->costing_method === CostingMethod::Standard) {
            return;
        }

        // A negative cost is only reachable when the receipt is fully consumed (preview refuses it otherwise):
        // the whole amount then goes to WIP/COGS/other and the spent layers keep their historical cost.
        if (! BigDecimal::of($plan['row']['new_unit_cost'])->isNegative()) {
            foreach ($plan['layers'] as $layer) {
                $layer->unit_cost = $plan['row']['new_unit_cost'];
                $layer->save();
            }
        }

        if ($inventory->isZero() || $plan['valuation'] === null) {
            return;
        }

        $valuation = $plan['valuation'];
        $qty = BigDecimal::of($valuation->qty_on_hand);
        $total = BigDecimal::of($valuation->total_value)->plus($inventory);

        if ($total->isNegative()) {
            throw new StockRuleException("The amount would make the stock value of {$item->sku} negative.", $field);
        }

        $valuation->total_value = (string) $total->toScale(4, RoundingMode::HalfUp);
        $valuation->average_cost = (string) $total->dividedBy($qty, 6, RoundingMode::HalfUp);
        $valuation->save();
        Item::query()->whereKey($item->id)->update(['average_cost' => $valuation->average_cost]);

        $positive = array_values(array_filter($plan['balances'], fn (StockBalance $balance): bool => BigDecimal::of($balance->qty_on_hand)->isPositive()));
        $sameLot = $plan['lot_id'] === null ? [] : array_values(array_filter($positive, fn (StockBalance $balance): bool => $balance->lot_id === $plan['lot_id']));
        $targets = $sameLot !== [] ? $sameLot : $positive;
        $targetQty = array_reduce($targets, fn (BigDecimal $sum, StockBalance $balance): BigDecimal => $sum->plus($balance->qty_on_hand), BigDecimal::zero());
        $left = $inventory;

        foreach ($targets as $index => $balance) {
            $share = $index === count($targets) - 1
                ? $left
                : $inventory->multipliedBy($balance->qty_on_hand)->dividedBy($targetQty, 4, RoundingMode::HalfUp);
            $left = $left->minus($share);
            $balance->value = (string) BigDecimal::of($balance->value)->plus($share)->toScale(4, RoundingMode::HalfUp);
            $balance->save();
        }
    }

    private function writeJournal(int $companyId, string $account, string $creditAccount, BigDecimal $amount, CarbonImmutable $date, string $memo, string $sourceType, int $sourceId): int
    {
        [$debit, $credit] = $amount->isPositive() ? [$account, $creditAccount] : [$creditAccount, $account];

        return InventoryJournalEntry::query()->create([
            'company_id' => $companyId,
            'stock_document_id' => null,
            'stock_move_id' => null,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'entry_date' => $date->toDateString(),
            'debit_account' => $debit,
            'credit_account' => $credit,
            'amount' => (string) $amount->abs()->toScale(4),
            'memo' => mb_substr($memo, 0, 250),
            'status' => JournalStatus::Pending,
        ])->id;
    }
}
