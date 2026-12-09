<?php

namespace App\Inventory;

use App\Accounting\BooksLock;
use App\Accounting\ChartResolver;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Enums\PostingAction;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\Tracking;
use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Events\StockDocumentReversed;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\InsufficientStockException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Posting\Leg;
use App\Inventory\Posting\LineRules;
use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\Enums\ReservationStatus;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ItemValuation;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OpeningBalanceImport;
use App\Models\PostingRequest;
use App\Models\Reservation;
use App\Models\Serial;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The only writer of stock moves, balances, valuations, cost layers and inventory journal entries.
 *
 * Every action runs in one transaction, is idempotent per key, and locks rows in a fixed order:
 * document → item_valuations (by item_id) → stock_balances (by item_id, location_id, lot_key).
 *
 * Domain events (StockDocumentPosted, StockDocumentReversed) are dispatched synchronously inside that same
 * transaction once moves and journals are written, so listeners (e.g. Purchasing) update their own tables
 * atomically with the post, and a listener exception rolls the post back.
 */
class PostingService
{
    /** Memo prefix of revaluation residual entries; a reversal recomputes its own instead of mirroring them. */
    public const RESIDUAL_MEMO = 'Revaluation difference';

    public function __construct(
        private readonly AccountResolver $accounts,
        private readonly DocumentNumberer $numberer,
        private readonly LineRules $lineRules,
        private readonly PurchaseOrderLink $purchaseOrderLink,
    ) {}

    /**
     * Post a draft that needs no approval (e.g. a vendor return created by Purchasing). Two-step transfers stop
     * in transit. Same key again → returns the earlier result and writes nothing.
     */
    public function post(StockDocument $document, User $user, string $idempotencyKey): StockDocument
    {
        return $this->run(PostingAction::Post, $document, $user, $idempotencyKey);
    }

    /** Post a document waiting for approval. Callers check the approver (see DocumentService::approve). */
    public function approve(StockDocument $document, User $user, string $idempotencyKey): StockDocument
    {
        return $this->run(PostingAction::Approve, $document, $user, $idempotencyKey);
    }

    /** Second leg of a two-step transfer: Transit → destination. */
    public function receive(StockDocument $document, User $user, string $idempotencyKey): StockDocument
    {
        return $this->run(PostingAction::Receive, $document, $user, $idempotencyKey);
    }

    /** Post a reversal document that mirrors every move of a posted document. Returns the reversal. */
    public function reverse(StockDocument $document, User $user, string $idempotencyKey): StockDocument
    {
        return $this->run(PostingAction::Reverse, $document, $user, $idempotencyKey);
    }

    private function run(PostingAction $action, StockDocument $document, User $user, string $key): StockDocument
    {
        $key = trim($key);

        if ($key === '') {
            throw new DocumentStateException('The request has no idempotency key. Reload the page and try again.', 'idempotency_key');
        }

        return DB::transaction(function () use ($action, $document, $user, $key): StockDocument {
            if (($replay = $this->replay($key, $document, $action)) !== null) {
                return $replay;
            }

            $locked = StockDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if (($replay = $this->replay($key, $locked, $action)) !== null) {
                return $replay;
            }

            $settings = InventorySetting::current();
            $result = match ($action) {
                PostingAction::Post => $this->postDocument($locked, $user, $settings, false),
                PostingAction::Approve => $this->postDocument($locked, $user, $settings, true),
                PostingAction::Receive => $this->receiveDocument($locked, $user, $settings),
                PostingAction::Reverse => $this->reverseDocument($locked, $user, $settings),
                PostingAction::Revalue => throw new DocumentStateException('Revaluations are posted by ReceiptRevaluationService.'),
                PostingAction::Subcontract, PostingAction::ExternalCost => throw new DocumentStateException('Subcontract steps are posted by ProductionOrderService.'),
            };

            PostingRequest::query()->create([
                'idempotency_key' => $key,
                'stock_document_id' => $locked->id,
                'action' => $action,
                'result_document_id' => $result->id,
                'user_id' => $user->id,
            ]);

            return $result;
        }, attempts: 3);
    }

    private function replay(string $key, StockDocument $document, PostingAction $action): ?StockDocument
    {
        $request = PostingRequest::query()->where('idempotency_key', $key)->lockForUpdate()->first();

        if ($request === null) {
            return null;
        }

        if ($request->stock_document_id !== $document->id || $request->action !== $action) {
            throw new DocumentStateException('This request was already used for another action. Reload the page and try again.', 'idempotency_key');
        }

        return StockDocument::query()->findOrFail($request->result_document_id);
    }

    private function postDocument(StockDocument $document, User $user, InventorySetting $settings, bool $approval): StockDocument
    {
        $expected = $approval ? DocumentStatus::ForApproval : DocumentStatus::Draft;

        if ($document->status !== $expected) {
            throw new DocumentStateException($this->stateMessage($document, $approval ? 'approved' : 'posted'));
        }

        if (! $approval && $document->doc_type->needsApproval($settings)) {
            throw new DocumentStateException("{$document->doc_type->label()} documents need approval. Submit it for approval instead.");
        }

        $this->assertPostingDate($document->posting_date, $user, $settings);
        $this->assertLinesComplete($document);

        $twoStep = $this->isTwoStep($document, $settings);
        $transit = $twoStep ? Location::system(LocationType::Transit) : null;
        $legs = [];

        foreach ($document->lines as $line) {
            [$item, $from, $to] = $this->lineParts($line);
            $legs[] = new Leg($line, $item, $from, $transit ?? $to, BigDecimal::of($line->qty_base), $line->lot_id);
        }

        $this->applyLegs($document, $legs, $user, $settings, $document->posting_date);

        $now = now();

        if ($approval) {
            $document->approved_by = $user->id;
            $document->approved_at = $now;
        }

        $document->status = $twoStep ? DocumentStatus::InTransit : DocumentStatus::Posted;
        $document->posted_by = $user->id;
        $document->posted_at = $now;
        $document->save();

        if ($approval) {
            ActivityLogger::record('stock_document.approved', $document, "Approved {$document->number}.");
        }

        ActivityLogger::record('stock_document.posted', $document, $twoStep
            ? "Posted {$document->number}; the stock is in transit until it is received."
            : "Posted {$document->number}.");

        if (! $twoStep) {
            event(new StockDocumentPosted($document));
        }

        return $document;
    }

    private function receiveDocument(StockDocument $document, User $user, InventorySetting $settings): StockDocument
    {
        if ($document->status !== DocumentStatus::InTransit) {
            throw new DocumentStateException($this->stateMessage($document, 'received'));
        }

        $today = CarbonImmutable::today();
        $this->assertPostingDate($today, $user, $settings);

        $transit = Location::system(LocationType::Transit);
        $document->loadMissing(['lines.item.baseUom', 'lines.toLocation']);
        $firstLegs = StockMove::query()
            ->where('document_id', $document->id)
            ->where('to_location_id', $transit->id)
            ->orderBy('id')
            ->get();
        $legs = [];

        foreach ($firstLegs as $move) {
            $line = $document->lines->firstWhere('id', $move->document_line_id);
            $item = $line?->item;
            $to = $line?->toLocation;

            if ($line === null || $item === null || $to === null) {
                throw new DocumentStateException("Line data of {$document->number} is missing.");
            }

            $leg = new Leg($line, $item, $transit, $to, BigDecimal::of($move->qty_base), $move->lot_id, $move);
            $leg->serialId = $move->serial_id;
            $legs[] = $leg;
        }

        $this->applyLegs($document, $legs, $user, $settings, $today);

        $document->status = DocumentStatus::Posted;
        $document->posted_by = $user->id;
        $document->posted_at = now();
        $document->save();

        ActivityLogger::record('stock_document.received', $document, "Received {$document->number} from transit.");

        event(new StockDocumentPosted($document));

        return $document;
    }

    private function reverseDocument(StockDocument $original, User $user, InventorySetting $settings): StockDocument
    {
        if ($original->status !== DocumentStatus::Posted) {
            throw new DocumentStateException($this->stateMessage($original, 'reversed'));
        }

        if ($original->reversed_by_id !== null) {
            throw new DocumentStateException("{$original->number} is already reversed.");
        }

        if ($original->reversal_of_id !== null) {
            throw new DocumentStateException("{$original->number} is itself a reversal and cannot be reversed. Post a new document instead.");
        }

        $today = CarbonImmutable::today();
        $this->assertPostingDate($today, $user, $settings);

        $reversal = new StockDocument([
            'doc_type' => $original->doc_type,
            'posting_date' => $today->toDateString(),
            'reference' => $original->reference,
            'partner_name' => $original->partner_name,
            'reason_code_id' => $original->reason_code_id,
            'from_location_id' => $original->to_location_id,
            'to_location_id' => $original->from_location_id,
            'notes' => "Reversal of {$original->number}.",
        ]);
        $reversal->company_id = $original->company_id;
        $reversal->number = $this->numberer->reversalNumber($original);
        $reversal->status = DocumentStatus::Posted;
        $reversal->reversal_of_id = $original->id;
        $reversal->source_type = $original->source_type;
        $reversal->source_id = $original->source_id;
        $reversal->created_by = $user->id;
        $reversal->posted_by = $user->id;
        $reversal->posted_at = now();
        $reversal->save();

        $original->loadMissing('lines');
        $lineMap = [];
        $linked = $this->purchaseOrderLink->enabled();

        foreach ($original->lines as $line) {
            $copy = new StockDocumentLine([
                'line_no' => $line->line_no,
                'item_id' => $line->item_id,
                'qty' => $line->qty,
                'uom_id' => $line->uom_id,
                'qty_base' => $line->qty_base,
                'from_location_id' => $line->to_location_id,
                'to_location_id' => $line->from_location_id,
                'lot_id' => $line->lot_id,
                'lot_no' => $line->lot_no,
                'expiry_date' => $line->expiry_date?->toDateString(),
                'serial_no' => $line->serial_no,
                'unit_cost' => $line->unit_cost,
                'notes' => $line->notes,
            ]);
            $copy->document_id = $reversal->id;

            if ($linked) {
                $copy->setAttribute(PurchaseOrderLink::COLUMN, $line->getAttribute(PurchaseOrderLink::COLUMN));
            }

            $copy->save();
            $lineMap[$line->id] = $copy;
        }

        $moves = StockMove::query()
            ->with(['item.baseUom', 'fromLocation', 'toLocation'])
            ->where('document_id', $original->id)
            ->orderByDesc('id')
            ->get();
        $legs = [];

        foreach ($moves as $move) {
            $line = $lineMap[$move->document_line_id] ?? null;

            if ($line === null || $move->item === null || $move->fromLocation === null || $move->toLocation === null) {
                throw new DocumentStateException("Move data of {$original->number} is missing.");
            }

            $leg = new Leg($line, $move->item, $move->toLocation, $move->fromLocation, BigDecimal::of($move->qty_base), $move->lot_id, $move, true);
            $leg->serialId = $move->serial_id;
            $legs[] = $leg;
        }

        $this->applyLegs($reversal, $legs, $user, $settings, $today);

        $original->reversed_by_id = $reversal->id;
        $original->save();

        ActivityLogger::record('stock_document.reversed', $original, "Reversed {$original->number} with {$reversal->number}.", [
            'reversal_id' => $reversal->id,
        ]);

        event(new StockDocumentReversed($reversal, $original));

        return $reversal;
    }

    /**
     * @param  list<Leg>  $legs
     */
    private function applyLegs(StockDocument $document, array $legs, User $user, InventorySetting $settings, CarbonInterface $postedAt): void
    {
        if ($document->doc_type === DocumentType::Dropship) {
            $this->applyDropshipLegs($document, $legs, $user, $postedAt);

            return;
        }

        foreach ($legs as $leg) {
            if (! $leg->isReversal && $leg->to->holdsStock() && $leg->to->status !== RecordStatus::Active) {
                throw new StockRuleException("{$leg->to->code} is deactivated. Choose an active location.", "lines.{$this->lineIndex($leg->line)}.to_location_id");
            }

            $this->resolveLot($leg, $settings);
        }

        $valuations = $this->lockValuations($document->company_id, $legs);
        $balances = $this->lockBalances($document->company_id, $legs);
        $this->consumeReservations($document, $legs, $balances);
        $lots = Lot::query()->whereIn('id', array_filter(array_map(fn (Leg $leg): ?int => $leg->lotId, $legs)))->get()->keyBy('id');
        $reasonCodeId = $document->reason_code_id;
        $originalJournals = $this->originalJournals($legs);

        foreach ($legs as $leg) {
            $qty = $leg->qty;
            $item = $leg->item;
            $valuation = $valuations[$item->id];
            $lot = $leg->lotId === null ? null : $lots->get($leg->lotId);

            if ($leg->from->holdsStock()) {
                $this->assertAvailable($document, $leg, $balances[$this->balanceKey($item->id, $leg->from->id, $leg->lotId)], $lot, $settings);
            }

            [$unitCost, $totalCost] = $this->costOf($document, $leg, $valuation);

            if ($leg->costFrom === null && $leg->from->holdsStock() && $leg->to->holdsStock()) {
                // A transfer that empties its source location carries that location's whole value along,
                // so location values keep adding up to the item's stock value.
                $source = $balances[$this->balanceKey($item->id, $leg->from->id, $leg->lotId)];

                if (BigDecimal::of($source->qty_on_hand)->isEqualTo($qty)) {
                    $totalCost = BigDecimal::of($source->value)->toScale(4, RoundingMode::HalfUp);
                    $unitCost = $totalCost->dividedBy($qty, 6, RoundingMode::HalfUp);
                }
            }

            $residual = $this->revalue($valuation, $leg, $unitCost, $totalCost);
            $this->serial($document, $leg);

            if ($leg->from->holdsStock()) {
                // A residual written off below leaves the stock side of the leg too.
                $this->changeBalance($balances[$this->balanceKey($item->id, $leg->from->id, $leg->lotId)], $qty->negated(), $totalCost->negated()->minus($residual));
            }

            if ($leg->to->holdsStock()) {
                $this->changeBalance($balances[$this->balanceKey($item->id, $leg->to->id, $leg->lotId)], $qty, $leg->from->holdsStock() ? $totalCost : $totalCost->minus($residual));
            }

            $move = StockMove::query()->create([
                'company_id' => $document->company_id,
                'item_id' => $item->id,
                'lot_id' => $leg->lotId,
                'serial_id' => $leg->serialId,
                'from_location_id' => $leg->from->id,
                'to_location_id' => $leg->to->id,
                'qty_base' => (string) $qty->toScale(4),
                'unit_cost' => (string) $unitCost->toScale(6, RoundingMode::HalfUp),
                'total_cost' => (string) $totalCost->toScale(4, RoundingMode::HalfUp),
                'posted_at' => $postedAt->toDateString(),
                'document_id' => $document->id,
                'document_line_id' => $leg->line->id,
                'reversal_of_id' => $leg->isReversal ? $leg->costFrom?->id : null,
                'created_by' => $user->id,
            ]);

            $this->costLayers($document, $leg, $move, $unitCost);
            $this->journal($document, $leg, $move, $totalCost, $reasonCodeId, $originalJournals, $postedAt);
            $this->purchasePriceVariance($document, $leg, $move, $totalCost, $postedAt);
            $this->residualJournal($document, $leg, $move, $residual, $postedAt);
        }

        foreach ($valuations as $valuation) {
            $valuation->save();
        }

        foreach ($balances as $balance) {
            $balance->save();
        }

        $now = now();
        $itemIds = array_keys($valuations);

        foreach ($valuations as $itemId => $valuation) {
            Item::query()->whereKey($itemId)->update(['average_cost' => $valuation->average_cost]);
        }

        Item::query()->whereIn('id', $itemIds)->whereNull('costing_locked_at')->update(['costing_locked_at' => $now]);
        Item::query()->whereIn('id', $itemIds)->whereNull('base_uom_locked_at')->update(['base_uom_locked_at' => $now]);
    }

    /**
     * Drop-ship: one move per line between the Supplier and Customer virtual locations at the line's unit cost × line
     * qty (the PO price). No stock balance, item valuation, cost layer or serial changes. Lot items record the lot on
     * the move (the lot row is created on first use, released; no quant). Journal per move: delivery (Supplier →
     * Customer) Dr Drop-ship clearing / Cr GRNI, return (Customer → Supplier) Dr GRNI / Cr Drop-ship clearing. A
     * reversal mirrors the original move and its journal entries.
     *
     * @param  list<Leg>  $legs
     */
    private function applyDropshipLegs(StockDocument $document, array $legs, User $user, CarbonInterface $postedAt): void
    {
        $originalJournals = $this->originalJournals($legs);

        foreach ($legs as $leg) {
            if ($leg->from->holdsStock() || $leg->to->holdsStock()) {
                throw new StockRuleException('Drop-ship lines move between the supplier and the customer only.', "lines.{$this->lineIndex($leg->line)}.item_id");
            }

            $this->resolveDropshipLot($leg);
            [$unitCost, $totalCost] = $leg->costFrom !== null
                ? [BigDecimal::of($leg->costFrom->unit_cost), BigDecimal::of($leg->costFrom->total_cost)]
                : $this->dropshipCost($leg);

            $move = StockMove::query()->create([
                'company_id' => $document->company_id,
                'item_id' => $leg->item->id,
                'lot_id' => $leg->lotId,
                'serial_id' => null,
                'from_location_id' => $leg->from->id,
                'to_location_id' => $leg->to->id,
                'qty_base' => (string) $leg->qty->toScale(4),
                'unit_cost' => (string) $unitCost->toScale(6, RoundingMode::HalfUp),
                'total_cost' => (string) $totalCost->toScale(4, RoundingMode::HalfUp),
                'posted_at' => $postedAt->toDateString(),
                'document_id' => $document->id,
                'document_line_id' => $leg->line->id,
                'reversal_of_id' => $leg->isReversal ? $leg->costFrom?->id : null,
                'created_by' => $user->id,
            ]);

            if ($leg->isReversal) {
                foreach ($originalJournals[(int) $leg->costFrom?->id] ?? [] as $entry) {
                    $this->writeJournal($document, $move, $entry->credit_account, $entry->debit_account, $entry->amount, $postedAt, "Reversal of {$entry->memo}");
                }

                continue;
            }

            if ($totalCost->isZero()) {
                continue;
            }

            $clearing = $this->accounts->code($leg->item, AccountRole::DropshipClearing);
            $grni = $this->accounts->code($leg->item, AccountRole::Grni);
            [$debit, $credit] = $leg->from->type === LocationType::Supplier ? [$clearing, $grni] : [$grni, $clearing];
            $this->writeJournal($document, $move, $debit, $credit, (string) $totalCost->toScale(4, RoundingMode::HalfUp), $postedAt, "{$document->number} {$leg->item->sku}");
        }

        $itemIds = array_values(array_unique(array_map(fn (Leg $leg): int => $leg->item->id, $legs)));
        Item::query()->whereIn('id', $itemIds)->whereNull('base_uom_locked_at')->update(['base_uom_locked_at' => now()]);
    }

    /** @return array{0: BigDecimal, 1: BigDecimal} unit cost per base unit (6 dp) and total (4 dp) of a drop-ship line */
    private function dropshipCost(Leg $leg): array
    {
        $field = "lines.{$this->lineIndex($leg->line)}.unit_cost";
        $lineCost = BigDecimal::of($leg->line->unit_cost ?? throw new StockRuleException("Enter the unit cost of {$leg->item->sku}.", $field));

        if ($lineCost->isNegative()) {
            throw new StockRuleException('The unit cost cannot be negative.', $field);
        }

        $total = BigDecimal::of($leg->line->qty)->multipliedBy($lineCost)->toScale(4, RoundingMode::HalfUp);

        return [$leg->qty->isZero() ? BigDecimal::zero() : $total->dividedBy($leg->qty, 6, RoundingMode::HalfUp), $total];
    }

    /** Drop-ship lot: the chosen lot, else the lot number (lot row created released on first use, no expiry needed). */
    private function resolveDropshipLot(Leg $leg): void
    {
        $item = $leg->item;

        if (! $item->isLotTracked()) {
            $leg->lotId = null;

            return;
        }

        if ($leg->lotId !== null || $leg->costFrom !== null) {
            return;
        }

        $line = $leg->line;
        $lotNo = trim((string) $line->lot_no);

        if ($lotNo === '') {
            throw new StockRuleException("Enter a lot number for {$item->sku}.", "lines.{$this->lineIndex($line)}.lot_no");
        }

        $lot = Lot::query()->firstOrCreate(
            ['item_id' => $item->id, 'lot_no' => $lotNo],
            ['company_id' => $item->company_id, 'expiry_date' => $line->expiry_date?->toDateString(), 'qc_status' => LotStatus::Released],
        );
        $leg->lotId = $lot->id;

        if ($line->lot_id !== $lot->id) {
            $line->lot_id = $lot->id;
            $line->save();
        }
    }

    /**
     * Phase 3 (reservations): outbound moves of a document whose source holds open reservations (a production
     * order) consume those reservations first, so the reserved stock becomes available to that document only.
     * Runs on the LOCKED balance rows, before the availability check.
     *
     * @param  list<Leg>  $legs
     * @param  array<string, StockBalance>  $balances
     */
    private function consumeReservations(StockDocument $document, array $legs, array $balances): void
    {
        if ($document->source_type === null || $document->source_id === null || $document->reversal_of_id !== null) {
            return;
        }

        foreach ($legs as $leg) {
            if ($leg->isReversal || ! $leg->from->holdsStock()) {
                continue;
            }

            $balance = $balances[$this->balanceKey($leg->item->id, $leg->from->id, $leg->lotId)];
            $remaining = $leg->qty;
            $reservations = Reservation::query()
                ->where('source_type', $document->source_type)
                ->where('source_id', $document->source_id)
                ->where('item_id', $leg->item->id)
                ->where('location_id', $leg->from->id)
                ->where('lot_key', $leg->lotId ?? 0)
                ->where('status', ReservationStatus::Open)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($reservations as $reservation) {
                if ($remaining->isNegativeOrZero()) {
                    break;
                }

                $open = BigDecimal::of($reservation->qty);
                $take = $open->isLessThan($remaining) ? $open : $remaining;
                $left = $open->minus($take);
                $reservation->qty = (string) $left->toScale(4);
                $reservation->status = $left->isZero() ? ReservationStatus::Consumed : ReservationStatus::Open;
                $reservation->save();

                $reserved = BigDecimal::of($balance->qty_reserved)->minus($take);
                $balance->qty_reserved = (string) ($reserved->isNegative() ? BigDecimal::zero() : $reserved)->toScale(4);
                $remaining = $remaining->minus($take);
            }
        }
    }

    /** Inbound lot items get their lot here (created on first receipt); outbound lines keep the chosen lot. */
    private function resolveLot(Leg $leg, InventorySetting $settings): void
    {
        $item = $leg->item;

        if (! $item->isLotTracked()) {
            $leg->lotId = null;

            return;
        }

        if ($leg->lotId !== null || $leg->from->holdsStock() || $leg->costFrom !== null) {
            return;
        }

        $line = $leg->line;
        $lotNo = trim((string) $line->lot_no);

        if ($lotNo === '') {
            throw new StockRuleException("Enter a lot number for {$item->sku}.", "lines.{$this->lineIndex($line)}.lot_no");
        }

        $lot = Lot::query()->where('item_id', $item->id)->where('lot_no', $lotNo)->first();

        if ($lot === null) {
            if ($item->has_expiry && $line->expiry_date === null) {
                throw new StockRuleException("Enter the expiry date of lot {$lotNo} ({$item->sku}).", "lines.{$this->lineIndex($line)}.expiry_date");
            }

            $lot = Lot::query()->create([
                'company_id' => $item->company_id,
                'item_id' => $item->id,
                'lot_no' => $lotNo,
                'expiry_date' => $line->expiry_date?->toDateString(),
                'qc_status' => $settings->enabled(Feature::QualityHold) && $item->qc_required ? LotStatus::Quarantine : LotStatus::Released,
            ]);
        }

        $leg->lotId = $lot->id;

        if ($line->lot_id !== $lot->id) {
            $line->lot_id = $lot->id;
            $line->save();
        }
    }

    /**
     * @param  list<Leg>  $legs
     * @return array<int, ItemValuation> keyed by item id
     */
    private function lockValuations(int $companyId, array $legs): array
    {
        $itemIds = array_values(array_unique(array_map(fn (Leg $leg): int => $leg->item->id, $legs)));
        sort($itemIds);
        $now = now();

        // Insert only the missing rows: INSERT IGNORE on an existing row takes a shared lock on MySQL, and two posts
        // upgrading that shared lock with FOR UPDATE below would deadlock each other.
        $missing = array_values(array_diff($itemIds, ItemValuation::query()->whereIn('item_id', $itemIds)->pluck('item_id')->all()));

        DB::table('item_valuations')->insertOrIgnore(array_map(fn (int $itemId): array => [
            'company_id' => $companyId,
            'item_id' => $itemId,
            'qty_on_hand' => 0,
            'total_value' => 0,
            'average_cost' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], $missing));

        $valuations = [];

        foreach (ItemValuation::query()->whereIn('item_id', $itemIds)->orderBy('item_id')->lockForUpdate()->get() as $valuation) {
            $valuations[$valuation->item_id] = $valuation;
        }

        return $valuations;
    }

    /**
     * @param  list<Leg>  $legs
     * @return array<string, StockBalance> keyed by balanceKey()
     */
    private function lockBalances(int $companyId, array $legs): array
    {
        $keys = [];

        foreach ($legs as $leg) {
            foreach ([$leg->from, $leg->to] as $location) {
                if ($location->holdsStock()) {
                    $keys[$this->balanceKey($leg->item->id, $location->id, $leg->lotId)] = [$leg->item->id, $location->id, $leg->lotId];
                }
            }
        }

        if ($keys === []) {
            return [];
        }

        uasort($keys, fn (array $a, array $b): int => [$a[0], $a[1], $a[2] ?? 0] <=> [$b[0], $b[1], $b[2] ?? 0]);
        $now = now();
        $query = fn (): Builder => StockBalance::query()
            ->where(function (Builder $query) use ($keys): void {
                foreach ($keys as [$itemId, $locationId, $lotId]) {
                    $query->orWhere(fn (Builder $tuple) => $tuple
                        ->where('item_id', $itemId)
                        ->where('location_id', $locationId)
                        ->where('lot_key', $lotId ?? 0));
                }
            })
            ->orderBy('item_id')
            ->orderBy('location_id')
            ->orderBy('lot_key');
        $existing = [];

        foreach ($query()->get(['item_id', 'location_id', 'lot_key']) as $row) {
            $existing[$this->balanceKey($row->item_id, $row->location_id, $row->lot_key === 0 ? null : $row->lot_key)] = true;
        }

        // Missing rows only (see lockValuations), still in key order.
        DB::table('stock_balances')->insertOrIgnore(array_values(array_map(fn (array $key): array => [
            'company_id' => $companyId,
            'item_id' => $key[0],
            'location_id' => $key[1],
            'lot_id' => $key[2],
            'lot_key' => $key[2] ?? 0,
            'qty_on_hand' => 0,
            'qty_reserved' => 0,
            'value' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ], array_diff_key($keys, $existing))));

        $rows = $query()->lockForUpdate()->get();

        $balances = [];

        foreach ($rows as $row) {
            $balances[$this->balanceKey($row->item_id, $row->location_id, $row->lot_id)] = $row;
        }

        return $balances;
    }

    private function balanceKey(int $itemId, int $locationId, ?int $lotId): string
    {
        return $itemId.':'.$locationId.':'.($lotId ?? 0);
    }

    /**
     * The check runs on the LOCKED balance row: two clerks posting the last units serialise here.
     */
    private function assertAvailable(StockDocument $document, Leg $leg, StockBalance $balance, ?Lot $lot, InventorySetting $settings): void
    {
        $item = $leg->item;
        $strict = ! $leg->isReversal && $document->doc_type->requiresReleasedStock();
        $held = $strict && ($leg->from->is_quarantine || ($lot !== null && ! $lot->isAvailable()));
        $available = $held
            ? BigDecimal::zero()
            : BigDecimal::of($balance->qty_on_hand)->minus($balance->qty_reserved);

        if ($available->isGreaterThanOrEqualTo($leg->qty)) {
            return;
        }

        $negativeAllowed = ! $held && $settings->enabled(Feature::NegativeStock) && $item->tracking === Tracking::None;

        if ($negativeAllowed) {
            return;
        }

        $precision = $item->baseUom->rounding_precision ?? 4;
        $uom = $item->baseUom->symbol ?? '';
        $where = $leg->from->code.($lot !== null ? " (lot {$lot->lot_no})" : '');
        $reason = $held ? ' The stock there is on quality hold.' : '';

        throw new InsufficientStockException(
            "Not enough stock of {$item->sku} in {$where}: ".Format::qty($available->isNegative() ? BigDecimal::zero() : $available, $precision)
            ." {$uom} available, ".Format::qty($leg->qty, $precision)." {$uom} requested.{$reason}",
            "lines.{$this->lineIndex($leg->line)}.qty",
        );
    }

    /** @return array{0: BigDecimal, 1: BigDecimal} unit cost (6 dp) and total cost (4 dp) */
    private function costOf(StockDocument $document, Leg $leg, ItemValuation $valuation): array
    {
        if ($leg->costFrom !== null) {
            return [BigDecimal::of($leg->costFrom->unit_cost), BigDecimal::of($leg->costFrom->total_cost)];
        }

        if ($leg->isInbound() && $leg->item->costing_method === CostingMethod::Standard) {
            return $this->standardCostOf($leg);
        }

        if ($leg->isInbound() && $document->doc_type->unitCostIsOptional() && $leg->line->unit_cost === null) {
            // Blank cost: current item cost per base unit (standard cost when set, else the moving average).
            $unit = $this->fallbackUnitCost($leg->item, $valuation->average_cost);

            return [$unit, $leg->qty->multipliedBy($unit)->toScale(4, RoundingMode::HalfUp)];
        }

        if ($leg->isInbound() && $document->doc_type->takesUnitCost()) {
            // The line's unit cost is per LINE unit (as on the supplier's paper); value per base unit follows.
            $field = "lines.{$this->lineIndex($leg->line)}.unit_cost";
            $lineCost = BigDecimal::of($leg->line->unit_cost ?? throw new StockRuleException("Enter the unit cost of {$leg->item->sku}.", $field));

            if ($lineCost->isNegative()) {
                throw new StockRuleException('The unit cost cannot be negative.', $field);
            }

            $total = BigDecimal::of($leg->line->qty)->multipliedBy($lineCost)->toScale(4, RoundingMode::HalfUp);

            return [$total->dividedBy($leg->qty, 6, RoundingMode::HalfUp), $total];
        }

        if ($leg->isOutbound() && BigDecimal::of($valuation->qty_on_hand)->isEqualTo($leg->qty)) {
            // The last units take the remaining value, so qty 0 means value 0 without an unbooked rounding residue.
            $total = BigDecimal::of($valuation->total_value)->toScale(4, RoundingMode::HalfUp);

            return [$total->dividedBy($leg->qty, 6, RoundingMode::HalfUp), $total];
        }

        $unit = BigDecimal::of($valuation->average_cost)->toScale(6, RoundingMode::HalfUp);

        return [$unit, $leg->qty->multipliedBy($unit)->toScale(4, RoundingMode::HalfUp)];
    }

    /** Item cost used for a blank inbound unit cost: the standard cost when set, else the moving average (per base unit). */
    public function fallbackUnitCost(Item $item, string|int|null $averageCost = null): BigDecimal
    {
        $standard = BigDecimal::of($item->standard_cost ?? '0');

        if ($standard->isPositive()) {
            return $standard->toScale(6, RoundingMode::HalfUp);
        }

        return BigDecimal::of($averageCost ?? $item->valuation->average_cost ?? $item->average_cost ?? '0')->toScale(6, RoundingMode::HalfUp);
    }

    /**
     * Moving average: inbound value moves re-average, outbound moves take value out at the current average.
     *
     * Returns the residual (4 dp) that had to be taken out of the stock value to keep it consistent with the
     * quantity: value left at qty 0, a negative value left on positive stock after a reversal, or the
     * re-costing of units issued short under negative stock. The caller books it to the adjustment account so
     * the journal still reconciles with item_valuations.
     */
    private function revalue(ItemValuation $valuation, Leg $leg, BigDecimal $unitCost, BigDecimal $totalCost): BigDecimal
    {
        if (! $leg->crossesBoundary()) {
            return BigDecimal::zero();
        }

        $before = BigDecimal::of($valuation->qty_on_hand);
        $qty = $before;
        $total = BigDecimal::of($valuation->total_value);
        $average = BigDecimal::of($valuation->average_cost);

        if ($leg->isInbound()) {
            if (! $leg->isReversal) {
                $average = $qty->isNegativeOrZero()
                    ? $unitCost
                    : $qty->multipliedBy($average)->plus($leg->qty->multipliedBy($unitCost))
                        ->dividedBy($qty->plus($leg->qty), 6, RoundingMode::HalfUp);
            }

            $qty = $qty->plus($leg->qty);
            $total = $total->plus($totalCost);
        } else {
            $qty = $qty->minus($leg->qty);
            $total = $total->minus($totalCost);
        }

        $target = $total;

        if ($qty->isZero()) {
            $target = BigDecimal::zero();
        } elseif ($leg->isInbound() && ! $leg->isReversal && $before->isNegative()) {
            // Stock was short: the new average applies to every unit now on hand.
            $target = $qty->multipliedBy($average);
        } elseif ($leg->isReversal && $qty->isPositive()) {
            if ($total->isNegative()) {
                $target = BigDecimal::zero();
            }

            $average = $target->dividedBy($qty, 6, RoundingMode::HalfUp);
        }

        $target = $target->toScale(4, RoundingMode::HalfUp);
        $valuation->qty_on_hand = (string) $qty->toScale(4);
        $valuation->total_value = (string) $target;
        $valuation->average_cost = (string) $average->toScale(6, RoundingMode::HalfUp);

        return $total->toScale(4, RoundingMode::HalfUp)->minus($target);
    }

    /** Book a revaluation residual (see revalue()) against the item's adjustment account, linked to the move. */
    private function residualJournal(StockDocument $document, Leg $leg, StockMove $move, BigDecimal $residual, CarbonInterface $postedAt): void
    {
        if ($residual->isZero()) {
            return;
        }

        // The residual sits in the stock this leg moved, so it uses that warehouse's inventory account.
        $inventory = app(ChartResolver::class)->inventoryCode($leg->item, ($leg->isInbound() ? $leg->to : $leg->from)->warehouse_id);
        $adjustment = $this->accounts->code($leg->item, AccountRole::Adjustment);
        [$debit, $credit] = $residual->isPositive() ? [$adjustment, $inventory] : [$inventory, $adjustment];

        $this->writeJournal($document, $move, $debit, $credit, (string) $residual->abs()->toScale(4), $postedAt, self::RESIDUAL_MEMO." {$document->number} {$leg->item->sku}");
    }

    private function changeBalance(StockBalance $balance, BigDecimal $qty, BigDecimal $value): void
    {
        $newQty = BigDecimal::of($balance->qty_on_hand)->plus($qty);
        $newValue = $newQty->isZero() ? BigDecimal::zero() : BigDecimal::of($balance->value)->plus($value);
        $balance->qty_on_hand = (string) $newQty->toScale(4);
        $balance->value = (string) $newValue->toScale(4, RoundingMode::HalfUp);
    }

    private function serial(StockDocument $document, Leg $leg): void
    {
        $item = $leg->item;

        if (! $item->isSerialTracked()) {
            return;
        }

        $field = "lines.{$this->lineIndex($leg->line)}.serial_no";
        $serial = $leg->serialId !== null
            ? Serial::query()->find($leg->serialId)
            : Serial::query()->where('item_id', $item->id)->where('serial_no', trim((string) $leg->line->serial_no))->first();

        if ($leg->isInbound()) {
            if ($serial === null) {
                $serial = Serial::query()->create([
                    'company_id' => $document->company_id,
                    'item_id' => $item->id,
                    'serial_no' => trim((string) $leg->line->serial_no),
                    'lot_id' => $leg->lotId,
                ]);
            } elseif ($serial->status === Serial::IN_STOCK) {
                throw new StockRuleException("Serial {$serial->serial_no} of {$item->sku} is already in stock.", $field);
            }
        } elseif ($serial === null || $serial->status !== Serial::IN_STOCK) {
            throw new StockRuleException("Serial {$leg->line->serial_no} of {$item->sku} is not in stock.", $field);
        }

        if ($leg->crossesBoundary()) {
            $serial->status = $leg->isInbound() ? Serial::IN_STOCK : Serial::OUT;
            $serial->save();
        }

        $leg->serialId = $serial->id;
    }

    /** Inbound value moves open a cost layer; outbound moves consume layers oldest-first (quantity only). */
    private function costLayers(StockDocument $document, Leg $leg, StockMove $move, BigDecimal $unitCost): void
    {
        if ($leg->isInbound()) {
            CostLayer::query()->create([
                'company_id' => $document->company_id,
                'item_id' => $leg->item->id,
                'stock_move_id' => $move->id,
                'qty_remaining' => (string) $leg->qty->toScale(4),
                'unit_cost' => (string) $unitCost->toScale(6, RoundingMode::HalfUp),
            ]);

            return;
        }

        if (! $leg->isOutbound()) {
            return;
        }

        $remaining = $leg->qty;
        // A reversal of a receipt takes back that receipt's own layer first (matters for FIFO later).
        $own = $leg->isReversal && $leg->costFrom !== null ? $leg->costFrom->id : 0;
        $layers = CostLayer::query()
            ->where('item_id', $leg->item->id)
            ->where('qty_remaining', '>', 0)
            ->orderByRaw('case when stock_move_id = ? then 0 else 1 end', [$own])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($layers as $layer) {
            if ($remaining->isNegativeOrZero()) {
                break;
            }

            $available = BigDecimal::of($layer->qty_remaining);
            $take = $available->isLessThan($remaining) ? $available : $remaining;
            $layer->qty_remaining = (string) $available->minus($take)->toScale(4);
            $layer->save();
            $remaining = $remaining->minus($take);
        }
    }

    /**
     * @param  list<Leg>  $legs
     * @return array<int, list<InventoryJournalEntry>> journal entries of reversed moves, keyed by move id
     */
    private function originalJournals(array $legs): array
    {
        $moveIds = [];

        foreach ($legs as $leg) {
            if ($leg->isReversal && $leg->costFrom !== null) {
                $moveIds[] = $leg->costFrom->id;
            }
        }

        $journals = [];

        if ($moveIds === []) {
            return $journals;
        }

        foreach (InventoryJournalEntry::query()->whereIn('stock_move_id', $moveIds)->orderBy('id')->get() as $entry) {
            $journals[(int) $entry->stock_move_id][] = $entry;
        }

        return $journals;
    }

    /**
     * @param  array<int, list<InventoryJournalEntry>>  $originalJournals
     */
    private function journal(
        StockDocument $document,
        Leg $leg,
        StockMove $move,
        BigDecimal $amount,
        ?int $reasonCodeId,
        array $originalJournals,
        CarbonInterface $postedAt,
    ): void {
        if (! $leg->crossesBoundary()) {
            $this->warehouseTransferJournal($document, $leg, $move, $amount, $originalJournals, $postedAt);

            return;
        }

        if ($leg->isReversal) {
            foreach ($originalJournals[(int) $leg->costFrom?->id] ?? [] as $entry) {
                if (str_starts_with((string) $entry->memo, self::RESIDUAL_MEMO)) {
                    continue;
                }

                $this->writeJournal($document, $move, $entry->credit_account, $entry->debit_account, $entry->amount, $postedAt, "Reversal of {$entry->memo}");
            }

            return;
        }

        if ($document->doc_type === DocumentType::VendorReturn) {
            $this->vendorReturnJournal($document, $leg, $move, $amount, $postedAt);

            return;
        }

        if ($amount->isZero()) {
            return;
        }

        $item = $leg->item;
        $chart = app(ChartResolver::class);
        $category = $this->categoryOf($item);
        $inventory = $chart->code(AccountRole::Inventory->value, $category, null, ($leg->isInbound() ? $leg->to : $leg->from)->warehouse_id);
        $type = $document->doc_type;
        $other = match (true) {
            $type === DocumentType::Receipt => $this->accounts->code($item, AccountRole::Grni),
            $type === DocumentType::Delivery => $this->accounts->code($item, AccountRole::Cogs),
            $type === DocumentType::Scrap => $chart->code(AccountRole::Loss->value, $category, $reasonCodeId),
            $type === DocumentType::OpeningBalance => $this->openingBalanceAccount($document),
            in_array($type, [DocumentType::ProductionIssue, DocumentType::ProductionOutput, DocumentType::ProductionReturn], true) => $this->accounts->code($item, AccountRole::Wip),
            default => $chart->code(AccountRole::Adjustment->value, $category, $reasonCodeId),
        };

        [$debit, $credit] = $leg->isInbound() ? [$inventory, $other] : [$other, $inventory];
        $this->writeJournal($document, $move, $debit, $credit, (string) $amount->toScale(4), $postedAt, "{$document->number} {$item->sku}");
    }

    /**
     * With accounts per warehouse, a move between two stock-holding locations whose warehouses map to different
     * inventory accounts moves the value between them (Dr destination, Cr source). A reversal mirrors it.
     *
     * @param  array<int, list<InventoryJournalEntry>>  $originalJournals
     */
    private function warehouseTransferJournal(StockDocument $document, Leg $leg, StockMove $move, BigDecimal $amount, array $originalJournals, CarbonInterface $postedAt): void
    {
        if (! $leg->from->holdsStock() || ! $leg->to->holdsStock()) {
            return;
        }

        if ($leg->isReversal) {
            foreach ($originalJournals[(int) $leg->costFrom?->id] ?? [] as $entry) {
                $this->writeJournal($document, $move, $entry->credit_account, $entry->debit_account, $entry->amount, $postedAt, "Reversal of {$entry->memo}");
            }

            return;
        }

        $chart = app(ChartResolver::class);

        if ($amount->isZero() || ! $chart->perWarehouse()) {
            return;
        }

        $category = $this->categoryOf($leg->item);
        $from = $chart->code(AccountRole::Inventory->value, $category, null, $leg->from->warehouse_id);
        $to = $chart->code(AccountRole::Inventory->value, $category, null, $leg->to->warehouse_id);

        if ($from !== $to) {
            $this->writeJournal($document, $move, $to, $from, (string) $amount->abs()->toScale(4), $postedAt, "{$document->number} {$leg->item->sku} warehouse transfer");
        }
    }

    private function categoryOf(Item $item): ?ItemCategory
    {
        return $item->category_id === null ? null : ($item->category ?? ItemCategory::query()->find($item->category_id));
    }

    /**
     * Return to vendor: the stock leaves at its valuation cost (Cr Inventory), the supplier credits the original
     * receipt cost (Dr GRNI at line unit cost × line qty; at the valuation cost when the line cost is blank) and
     * the difference goes to purchase price variance (Dr PPV when the return cost is below valuation, a loss;
     * else Cr PPV). Every entry is one balanced Dr/Cr pair linked to the document and move.
     */
    private function vendorReturnJournal(StockDocument $document, Leg $leg, StockMove $move, BigDecimal $amount, CarbonInterface $postedAt): void
    {
        $item = $leg->item;
        $line = $leg->line;
        $value = $amount->toScale(4, RoundingMode::HalfUp);
        $returnCost = $value;

        if ($line->unit_cost !== null) {
            $lineCost = BigDecimal::of($line->unit_cost);

            if ($lineCost->isNegative()) {
                throw new StockRuleException('The unit cost cannot be negative.', "lines.{$this->lineIndex($line)}.unit_cost");
            }

            $returnCost = BigDecimal::of($line->qty)->multipliedBy($lineCost)->toScale(4, RoundingMode::HalfUp);
        }

        // Clears the inventory account the receipt debited: the warehouse the goods leave from.
        $inventory = app(ChartResolver::class)->inventoryCode($item, $leg->from->warehouse_id);
        $grni = $this->accounts->code($item, AccountRole::Grni);
        $ppv = VarianceAccounts::code(VarianceAccounts::PPV);
        $matched = $returnCost->isLessThan($value) ? $returnCost : $value;
        $variance = $returnCost->minus($value);

        if ($matched->isPositive()) {
            $this->writeJournal($document, $move, $grni, $inventory, (string) $matched, $postedAt, "{$document->number} {$item->sku}");
        }

        if ($variance->isNegative()) {
            $this->writeJournal($document, $move, $ppv, $inventory, (string) $variance->abs(), $postedAt, "Price variance {$document->number} {$item->sku}");
        } elseif ($variance->isPositive()) {
            $this->writeJournal($document, $move, $grni, $ppv, (string) $variance, $postedAt, "Price variance {$document->number} {$item->sku}");
        }
    }

    private function writeJournal(StockDocument $document, StockMove $move, string $debit, string $credit, string $amount, CarbonInterface $date, string $memo): void
    {
        InventoryJournalEntry::query()->create([
            'company_id' => $document->company_id,
            'stock_document_id' => $document->id,
            'stock_move_id' => $move->id,
            'entry_date' => $date->toDateString(),
            'debit_account' => $debit,
            'credit_account' => $credit,
            'amount' => $amount,
            'memo' => mb_substr($memo, 0, 250),
            'status' => JournalStatus::Pending,
        ]);
    }

    private function openingBalanceAccount(StockDocument $document): string
    {
        if ($document->source_type === (new OpeningBalanceImport)->getMorphClass() && $document->source_id !== null) {
            $account = OpeningBalanceImport::query()->whereKey($document->source_id)->value('counter_account');

            if (is_string($account) && $account !== '') {
                return $account;
            }
        }

        return app(ChartResolver::class)->code(AccountRole::OpeningBalance->value);
    }

    public function assertPostingDate(CarbonInterface $date, User $user, InventorySetting $settings): void
    {
        $day = $date->toDateString();

        if ($day > CarbonImmutable::today()->toDateString()) {
            throw new PostingDateException('The posting date cannot be in the future.', 'posting_date');
        }

        // Closed books win over back-dating permission.
        app(BooksLock::class)->assertOpen($date, 'posting_date');

        $frozen = $settings->stock_frozen_until;

        if ($frozen !== null && $day <= $frozen->toDateString() && ! $user->hasPermission('inventory.backdate')) {
            throw new PostingDateException(
                "Posting date is on or before the stock freeze ({$frozen->format('d M Y')}). Use a later date or ask someone with back-dating permission to post it.",
                'posting_date',
            );
        }
    }

    private function assertLinesComplete(StockDocument $document): void
    {
        $document->load(['lines.item.baseUom', 'lines.fromLocation', 'lines.toLocation', 'lines.lot', 'reasonCode']);

        foreach ($this->lineRules->problems($document) as $field => $message) {
            throw new StockRuleException($message, $field);
        }
    }

    /** Two-step when the feature is on and a transfer line crosses warehouses. */
    public function isTwoStep(StockDocument $document, InventorySetting $settings): bool
    {
        if ($document->doc_type !== DocumentType::Transfer || ! $settings->enabled(Feature::TwoStepTransfers)) {
            return false;
        }

        $document->loadMissing(['lines.fromLocation', 'lines.toLocation']);

        // Transfers to or from a subcontractor location (subcontract send / return) post in one step.
        return $document->lines->contains(
            fn (StockDocumentLine $line): bool => $line->fromLocation?->warehouse_id !== $line->toLocation?->warehouse_id
                && $line->fromLocation?->isSubcontractor() !== true && $line->toLocation?->isSubcontractor() !== true,
        );
    }

    /** @return array{0: Item, 1: Location, 2: Location} */
    private function lineParts(StockDocumentLine $line): array
    {
        $item = $line->item;
        $from = $line->fromLocation;
        $to = $line->toLocation;

        if ($item === null || $from === null || $to === null) {
            throw new StockRuleException("Line {$line->line_no} is incomplete.", "lines.{$this->lineIndex($line)}.item_id");
        }

        return [$item, $from, $to];
    }

    private function lineIndex(StockDocumentLine $line): int
    {
        return max(0, $line->line_no - 1);
    }

    // ------------------------------------------------------------------ Phase 4A – standard costing

    /**
     * Standard cost items: every inbound value move (receipt, adjustment gain, opening balance, production output)
     * enters at the item's standard cost, so the average stays at standard and outbound moves leave at standard.
     *
     * @return array{0: BigDecimal, 1: BigDecimal} unit cost (6 dp) and total cost (4 dp)
     */
    private function standardCostOf(Leg $leg): array
    {
        $standard = BigDecimal::of($leg->item->standard_cost ?? '0')->toScale(6, RoundingMode::HalfUp);

        if (! $standard->isPositive()) {
            throw new StockRuleException("Set the standard cost of {$leg->item->sku} before posting it.", "lines.{$this->lineIndex($leg->line)}.item_id");
        }

        return [$standard, $leg->qty->multipliedBy($standard)->toScale(4, RoundingMode::HalfUp)];
    }

    /**
     * Receipt of a standard cost item: inventory was debited at standard (Dr Inventory / Cr GRNI). The difference
     * to the supplier price goes to purchase price variance: Dr PPV / Cr GRNI when the price is above standard,
     * Dr GRNI / Cr PPV when below. Linked to the move, so a reversal mirrors it.
     */
    private function purchasePriceVariance(StockDocument $document, Leg $leg, StockMove $move, BigDecimal $standardTotal, CarbonInterface $postedAt): void
    {
        $item = $leg->item;

        if ($leg->isReversal || $document->doc_type !== DocumentType::Receipt || ! $leg->isInbound()
            || $item->costing_method !== CostingMethod::Standard || $leg->line->unit_cost === null) {
            return;
        }

        $actual = BigDecimal::of($leg->line->qty)->multipliedBy($leg->line->unit_cost)->toScale(4, RoundingMode::HalfUp);
        $variance = $actual->minus($standardTotal);

        if ($variance->isZero()) {
            return;
        }

        $ppv = VarianceAccounts::code(VarianceAccounts::PPV);
        $grni = $this->accounts->code($item, AccountRole::Grni);
        [$debit, $credit] = $variance->isPositive() ? [$ppv, $grni] : [$grni, $ppv];
        $this->writeJournal($document, $move, $debit, $credit, (string) $variance->abs()->toScale(4), $postedAt, "PPV {$document->number} {$item->sku}");
    }

    private function stateMessage(StockDocument $document, string $action): string
    {
        return match ($document->status) {
            DocumentStatus::Posted => "{$document->number} is already posted and cannot be {$action}.",
            DocumentStatus::Cancelled => "{$document->number} is cancelled and cannot be {$action}.",
            DocumentStatus::InTransit => "{$document->number} is in transit; receive it instead.",
            DocumentStatus::ForApproval => "{$document->number} is waiting for approval.",
            DocumentStatus::Draft => "{$document->number} is still a draft.",
        };
    }
}
