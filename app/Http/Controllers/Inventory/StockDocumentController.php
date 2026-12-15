<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Http\Requests\Inventory\SaveStockDocumentRequest;
use App\Inventory\AccountResolver;
use App\Inventory\DocumentService;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\InventoryException;
use App\Inventory\Format;
use App\Inventory\InventoryBootstrapper;
use App\Inventory\Posting\LineRules;
use App\Inventory\PostingService;
use App\Inventory\StockFigures;
use App\Inventory\UomConverter;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\StockMove;
use App\Models\Uom;
use App\Models\User;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class StockDocumentController extends Controller
{
    use InventoryPages;

    public function __construct(
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
        private readonly LineRules $lineRules,
        private readonly StockFigures $figures,
        private readonly AccountResolver $accounts,
        private readonly UomConverter $converter,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', StockDocument::class);

        $filters = $this->filters($request);
        $base = $this->filteredQuery($filters);
        $documents = (clone $base)
            ->when($filters['status'] !== '', fn (Builder $query) => $query->where('status', $filters['status']))
            ->with(['fromLocation', 'toLocation', 'creator:id,name', 'lines.fromLocation', 'lines.toLocation'])
            ->withCount('lines')
            ->orderByDesc('posting_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($documents->currentPage() > $documents->lastPage()) {
            return to_route('inventory.documents.index', [...$filters, 'page' => $documents->lastPage()]);
        }

        $costs = $this->canSeeCosts();
        $values = $costs ? $this->documentValues(array_map(fn (StockDocument $document): int => $document->id, $documents->items())) : [];
        $counts = (clone $base)->selectRaw('status, count(*) as aggregate')->groupBy('status')->pluck('aggregate', 'status');

        return Inertia::render('inventory/documents/index', [
            'filters' => $filters,
            'statusCounts' => [
                'all' => (int) $counts->sum(),
                'draft' => (int) ($counts[DocumentStatus::Draft->value] ?? 0),
                'for_approval' => (int) ($counts[DocumentStatus::ForApproval->value] ?? 0),
                'posted' => (int) ($counts[DocumentStatus::Posted->value] ?? 0),
                'cancelled' => (int) ($counts[DocumentStatus::Cancelled->value] ?? 0),
            ],
            'types' => $this->typeOptions(DocumentType::listed()),
            'warehouses' => Warehouse::query()->where('company_id', Company::current()->id)->orderBy('code')->get()
                ->map(fn (Warehouse $warehouse): array => ['id' => $warehouse->id, 'code' => $warehouse->code, 'name' => $warehouse->name])->values()->all(),
            'documents' => $documents->through(fn (StockDocument $document): array => [
                'id' => $document->id,
                'number' => $document->number,
                'type_label' => $document->doc_type->label(),
                'posting_date' => $document->posting_date->toDateString(),
                'route' => $this->routeCodes($document),
                'partner_name' => $document->partner_name,
                'line_count' => (int) $document->getAttribute('lines_count'),
                'value' => $costs ? Format::money($values[$document->id] ?? '0') : null,
                'created_by' => $this->userName($document->creator),
                'status' => $document->status->value,
            ]),
            'pageSizes' => $this->pageSizes,
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('create', StockDocument::class);
        app(InventoryBootstrapper::class)->ensureForCompany(Company::current());

        $type = DocumentType::tryFrom($this->queryString($request, 'type'));
        $type = in_array($type, DocumentType::manual(), true) ? $type : DocumentType::Receipt;

        return Inertia::render('inventory/documents/show', [
            'document' => null,
            'type' => $type->value,
            ...$this->pageProps(null, $request->user()),
        ]);
    }

    public function store(SaveStockDocumentRequest $request): RedirectResponse
    {
        $document = $this->documents->createDraft($this->actor($request), $request->documentType(), $request->documentData());
        Inertia::flash('message', "Draft {$document->number} saved.");

        return to_route('inventory.documents.show', $document);
    }

    public function show(Request $request, StockDocument $document): Response
    {
        Gate::authorize('view', $document);

        return Inertia::render('inventory/documents/show', [
            'document' => $this->documentDetails($document),
            'type' => $document->doc_type->value,
            ...$this->pageProps($document, $request->user()),
        ]);
    }

    public function update(SaveStockDocumentRequest $request, StockDocument $document): RedirectResponse
    {
        $data = $request->documentData();

        if (! $this->canSeeCosts()) {
            // The page sends null for costs it hides from this user: keep the draft's cost (matched by line id).
            $costs = $document->lines()->pluck('unit_cost', 'id');

            foreach ($data['lines'] as $index => $line) {
                $cost = isset($line['id']) && ($line['unit_cost'] ?? null) === null ? $costs->get($line['id']) : null;

                if ($cost !== null) {
                    $data['lines'][$index]['unit_cost'] = (string) $cost;
                }
            }
        }

        $this->documents->updateDraft($document, $this->actor($request), $data);
        Inertia::flash('message', 'Draft saved.');

        return to_route('inventory.documents.show', $document);
    }

    public function submit(Request $request, StockDocument $document): RedirectResponse
    {
        Gate::authorize('submit', $document);
        $this->documents->submit($document, $this->actor($request));
        Inertia::flash('message', "{$document->number} was sent for approval.");

        return to_route('inventory.documents.show', $document);
    }

    public function approve(Request $request, StockDocument $document): RedirectResponse
    {
        Gate::authorize('approve', $document);
        $result = $this->documents->approve($document, $this->actor($request), $this->idempotencyKey($request));
        Inertia::flash('message', "{$result->number} approved and posted.");

        return to_route('inventory.documents.show', $result);
    }

    public function post(Request $request, StockDocument $document): RedirectResponse
    {
        Gate::authorize('post', $document);
        $result = $this->posting->post($document, $this->actor($request), $this->idempotencyKey($request));
        Inertia::flash('message', $result->status === DocumentStatus::InTransit
            ? "{$result->number} posted. The stock is in transit until it is received."
            : "{$result->number} posted.");

        return to_route('inventory.documents.show', $result);
    }

    public function cancel(Request $request, StockDocument $document): RedirectResponse
    {
        Gate::authorize('cancel', $document);
        $this->documents->cancel($document, $this->actor($request));
        Inertia::flash('message', "{$document->number} cancelled.");

        return to_route('inventory.documents.show', $document);
    }

    public function reverse(Request $request, StockDocument $document): RedirectResponse
    {
        Gate::authorize('reverse', $document);
        $reversal = $this->posting->reverse($document, $this->actor($request), $this->idempotencyKey($request));
        Inertia::flash('message', "{$document->number} reversed by {$reversal->number}.");

        return to_route('inventory.documents.show', $reversal);
    }

    public function receive(Request $request, StockDocument $document): RedirectResponse
    {
        Gate::authorize('receive', $document);
        $result = $this->documents->receive($document, $this->actor($request), $this->idempotencyKey($request));
        Inertia::flash('message', "{$result->number} received.");

        return to_route('inventory.documents.show', $result);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    private function idempotencyKey(Request $request): string
    {
        $request->validate(['idempotency_key' => ['required', 'string', 'max:100']], [
            'idempotency_key.required' => 'The request has no idempotency key. Reload the page and try again.',
        ]);

        return $request->string('idempotency_key')->trim()->value();
    }

    /**
     * @return array{type: string, status: string, search: string, warehouse: int|null, from: string, to: string, per_page: int, page: int}
     */
    private function filters(Request $request): array
    {
        $page = $this->pageFilters($request);
        $type = DocumentType::tryFrom($this->queryString($request, 'type'));
        $status = DocumentStatus::tryFrom($this->queryString($request, 'status'));

        return [
            'type' => $type->value ?? '',
            'status' => $status->value ?? '',
            'search' => $page['search'],
            'warehouse' => $this->queryInt($request, 'warehouse'),
            'from' => $this->queryDate($request, 'from'),
            'to' => $this->queryDate($request, 'to'),
            'per_page' => $page['per_page'],
            'page' => $page['page'],
        ];
    }

    /**
     * Every filter except status (status tabs show counts across the other filters).
     *
     * @param  array{type: string, status: string, search: string, warehouse: int|null, from: string, to: string, per_page: int, page: int}  $filters
     * @return Builder<StockDocument>
     */
    private function filteredQuery(array $filters): Builder
    {
        $pattern = '%'.$filters['search'].'%';

        return StockDocument::query()
            ->where('company_id', Company::current()->id)
            ->when($filters['type'] !== '', fn (Builder $query) => $query->where('doc_type', $filters['type']))
            ->when($filters['from'] !== '', fn (Builder $query) => $query->whereDate('posting_date', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn (Builder $query) => $query->whereDate('posting_date', '<=', $filters['to']))
            ->when($filters['warehouse'] !== null, fn (Builder $query) => $query->whereHas('lines', fn (Builder $line) => $line
                ->whereHas('fromLocation', fn (Builder $location) => $location->where('warehouse_id', $filters['warehouse']))
                ->orWhereHas('toLocation', fn (Builder $location) => $location->where('warehouse_id', $filters['warehouse']))))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('number', $pattern)
                ->orWhereLike('reference', $pattern)
                ->orWhereLike('partner_name', $pattern)
                ->orWhereHas('lines', fn (Builder $line) => $line
                    ->whereLike('lot_no', $pattern)
                    ->orWhereHas('item', fn (Builder $item) => $item->whereLike('sku', $pattern)->orWhereLike('name', $pattern)))));
    }

    /**
     * Value per document: first-leg move costs once posted, else Σ qty × unit cost of the lines.
     *
     * @param  array<int, int>  $ids
     * @return array<int, BigDecimal>
     */
    private function documentValues(array $ids): array
    {
        $values = [];
        $seenLines = [];

        foreach (StockMove::query()->whereIn('document_id', $ids)->orderBy('id')->get(['id', 'document_id', 'document_line_id', 'total_cost']) as $move) {
            if (isset($seenLines[$move->document_line_id ?? -$move->id])) {
                continue;
            }

            $seenLines[$move->document_line_id ?? -$move->id] = true;
            $values[$move->document_id] = ($values[$move->document_id] ?? BigDecimal::zero())->plus($move->total_cost);
        }

        foreach (StockDocumentLine::query()->whereIn('document_id', array_diff($ids, array_keys($values)))->whereNotNull('unit_cost')->get(['document_id', 'qty', 'unit_cost']) as $line) {
            $values[$line->document_id] = ($values[$line->document_id] ?? BigDecimal::zero())
                ->plus(BigDecimal::of($line->qty)->multipliedBy((string) $line->unit_cost)->toScale(4, RoundingMode::HalfUp));
        }

        return $values;
    }

    /** "VAL/RM → V/CUS" from the header locations, falling back to the first line. */
    private function routeCodes(StockDocument $document): string
    {
        $line = $document->lines->first();
        $from = $document->fromLocation ?? $line?->fromLocation;
        $to = $document->toLocation ?? $line?->toLocation;

        return ($from->code ?? '—').' → '.($to->code ?? '—');
    }

    /**
     * @param  list<DocumentType>  $types
     * @return list<array{value: string, label: string, needs_approval: bool}>
     */
    private function typeOptions(array $types): array
    {
        $settings = InventorySetting::current();

        return array_map(fn (DocumentType $type): array => [
            'value' => $type->value,
            'label' => $type->label(),
            'needs_approval' => $type->needsApproval($settings),
        ], $types);
    }

    /** @return array<string, mixed> */
    private function pageProps(?StockDocument $document, mixed $user): array
    {
        $user = $user instanceof User ? $user : null;
        $settings = InventorySetting::current();

        // The create screen offers the manual types only (vendor returns come from Purchasing); an existing
        // document of another type still gets its own label.
        $types = DocumentType::manual();

        if ($document !== null && ! in_array($document->doc_type, $types, true)) {
            $types[] = $document->doc_type;
        }

        return [
            'types' => $this->typeOptions($types),
            'options' => $this->options($document),
            'journalPreview' => $document !== null && $this->canSeeCosts() ? $this->journalPreview($document) : null,
            'checks' => $document !== null && $user !== null ? $this->checks($document, $user, $settings) : [],
            'activity' => $document === null ? [] : $this->activity($document),
            'can' => $this->abilities($document, $settings),
            'idempotencyKey' => (string) Str::uuid(),
            'frozenUntil' => $settings->stock_frozen_until?->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function documentDetails(StockDocument $document): array
    {
        $document->load(['lines.item.baseUom', 'lines.item.valuation', 'lines.uom', 'lines.lot', 'lines.fromLocation', 'lines.toLocation', 'creator:id,name', 'reversalOf:id,number', 'reversedBy:id,number']);
        $costs = $this->canSeeCosts();
        $moveCosts = $this->lineMoveCosts($document);
        $total = BigDecimal::zero();
        $lines = [];

        foreach ($document->lines as $line) {
            // A blank cost on an unposted inbound line: show the approver the item cost posting will use.
            $estimate = ! isset($moveCosts[$line->id]) && $line->item !== null && $this->usesItemCost($document, $line)
                ? $this->posting->fallbackUnitCost($line->item)
                : null;
            $amount = $moveCosts[$line->id] ?? match (true) {
                $estimate !== null => BigDecimal::of($line->qty_base)->multipliedBy($estimate)->toScale(4, RoundingMode::HalfUp),
                $line->unit_cost === null => null,
                default => BigDecimal::of($line->qty)->multipliedBy($line->unit_cost)->toScale(4, RoundingMode::HalfUp),
            };
            $total = $total->plus($amount ?? BigDecimal::zero());
            $precision = $line->item->baseUom->rounding_precision ?? 4;
            $lines[] = [
                'id' => $line->id,
                'item_id' => $line->item_id,
                'item_label' => $line->item?->label() ?? '',
                'qty' => Format::raw($line->qty),
                'uom_id' => $line->uom_id,
                'uom_symbol' => $line->uom->symbol ?? '',
                'qty_base' => Format::qty($line->qty_base, $precision),
                'base_uom_symbol' => $line->item->baseUom->symbol ?? '',
                'direction' => $this->direction($document, $line),
                'from_location_id' => $line->from_location_id,
                'to_location_id' => $line->to_location_id,
                'lot_id' => $line->lot_id,
                'lot_no' => $line->lot_no,
                'expiry_date' => $line->expiry_date?->toDateString(),
                'serial_no' => $line->serial_no,
                'unit_cost' => $costs ? Format::raw($line->unit_cost) : null,
                'estimated_unit_cost' => $costs && $estimate !== null ? Format::cost($estimate) : null,
                'amount' => $costs && $amount !== null ? Format::money($amount) : null,
            ];
        }

        return [
            'id' => $document->id,
            'number' => $document->number,
            'doc_type' => $document->doc_type->value,
            'status' => $document->status->value,
            'posting_date' => $document->posting_date->toDateString(),
            'reference' => $document->reference,
            'partner_name' => $document->partner_name,
            'reason_code_id' => $document->reason_code_id,
            'from_location_id' => $document->from_location_id,
            'to_location_id' => $document->to_location_id,
            'notes' => $document->notes,
            'created_by_name' => $this->userName($document->creator),
            'created_at' => $document->created_at?->toIso8601String(),
            'reversal_of' => $document->reversalOf === null ? null : ['id' => $document->reversalOf->id, 'number' => $document->reversalOf->number],
            'reversed_by' => $document->reversedBy === null ? null : ['id' => $document->reversedBy->id, 'number' => $document->reversedBy->number],
            'lines' => $lines,
            'total' => $costs ? Format::money($total) : null,
        ];
    }

    private function direction(StockDocument $document, StockDocumentLine $line): ?string
    {
        if (! $document->doc_type->isAdjustment()) {
            return null;
        }

        return $line->fromLocation?->type === LocationType::Adjustment ? 'gain' : 'loss';
    }

    /**
     * First-leg move cost per line of a posted document.
     *
     * @return array<int, BigDecimal>
     */
    private function lineMoveCosts(StockDocument $document): array
    {
        $costs = [];

        foreach (StockMove::query()->where('document_id', $document->id)->orderBy('id')->get(['document_line_id', 'total_cost']) as $move) {
            if ($move->document_line_id !== null && ! isset($costs[$move->document_line_id])) {
                $costs[$move->document_line_id] = BigDecimal::of($move->total_cost);
            }
        }

        return $costs;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function options(?StockDocument $document = null): array
    {
        // Subcontractor locations are never offered for picking (only the subcontract flows move stock there); a
        // document that already uses one still gets its label.
        $shown = $document === null ? [] : $document->lines()->get(['from_location_id', 'to_location_id'])
            ->flatMap(fn (StockDocumentLine $line): array => [$line->from_location_id, $line->to_location_id])
            ->push($document->from_location_id, $document->to_location_id)
            ->filter()->unique()->values()->all();

        $companyId = Company::current()->id;
        $items = Item::query()
            ->with(['baseUom', 'conversions.uom'])
            ->where('company_id', $companyId)
            ->where('status', RecordStatus::Active)
            ->orderBy('sku')
            ->get();
        $uoms = Uom::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->get();

        return [
            'items' => $items->map(fn (Item $item): array => [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'base_uom_id' => $item->base_uom_id,
                'tracking' => $item->tracking->value,
                'has_expiry' => $item->has_expiry,
                'uoms' => $this->itemUoms($item, $uoms->all()),
            ])->values()->all(),
            'locations' => Location::query()
                ->where('company_id', $companyId)
                ->where('status', RecordStatus::Active)
                ->where(fn (Builder $query) => $query->where('type', '!=', LocationType::Subcontractor)->orWhereIn('id', $shown))
                ->orderBy('is_system')
                ->orderBy('code')
                ->get()
                ->map(fn (Location $location): array => [
                    'id' => $location->id,
                    'label' => $location->isSubcontractor() ? "{$location->code} (at subcontractor)" : $location->label(),
                    'type' => $location->type->value,
                ])->values()->all(),
            'reasonCodes' => ReasonCode::query()
                ->where('company_id', $companyId)
                ->where('status', RecordStatus::Active)
                ->orderBy('code')
                ->get()
                ->map(fn (ReasonCode $reason): array => [
                    'id' => $reason->id,
                    'code' => $reason->code,
                    'name' => $reason->name,
                    'affects' => $reason->affects->value,
                ])->values()->all(),
            'lots' => Lot::query()
                ->where('company_id', $companyId)
                ->whereHas('item', fn (Builder $query) => $query->where('status', RecordStatus::Active))
                ->whereIn('id', StockBalance::query()->where('qty_on_hand', '>', 0)->whereNotNull('lot_id')
                    ->whereHas('location', fn (Builder $location) => $location->where('type', '!=', LocationType::Subcontractor))
                    ->select('lot_id'))
                ->orderBy('expiry_date')
                ->orderBy('lot_no')
                ->get()
                ->map(fn (Lot $lot): array => [
                    'id' => $lot->id,
                    'item_id' => $lot->item_id,
                    'lot_no' => $lot->lot_no,
                    'expiry_date' => $lot->expiry_date?->toDateString(),
                    'status' => $lot->qc_status->value,
                ])->values()->all(),
        ];
    }

    /**
     * Units the item can be entered in, with the number of base units per unit.
     *
     * @param  array<int, Uom>  $uoms
     * @return list<array{id: int, symbol: string, factor: string}>
     */
    private function itemUoms(Item $item, array $uoms): array
    {
        $options = [];

        foreach ($uoms as $uom) {
            $sameCategory = $item->baseUom !== null && $uom->category_id === $item->baseUom->category_id;
            $converted = $item->conversions->firstWhere('uom_id', $uom->id);

            if (! $sameCategory && $converted === null) {
                continue;
            }

            $options[] = [
                'id' => $uom->id,
                'symbol' => $uom->symbol,
                'factor' => (string) ($converted !== null
                    ? BigDecimal::of($converted->factor_to_base)->strippedOfTrailingZeros()
                    : $this->converter->factor($item, $uom)->toScale(8, RoundingMode::HalfUp)->strippedOfTrailingZeros()),
            ];
        }

        usort($options, fn (array $a, array $b): int => [$a['id'] !== $item->base_uom_id, $a['symbol']] <=> [$b['id'] !== $item->base_uom_id, $b['symbol']]);

        return $options;
    }

    /** @return array{debit: string, credit: string, amount: string}|null */
    private function journalPreview(StockDocument $document): ?array
    {
        $entries = InventoryJournalEntry::query()->where('stock_document_id', $document->id)->orderBy('id')->get();

        if ($entries->isNotEmpty()) {
            $first = $entries->first();
            $amount = BigDecimal::zero();

            foreach ($entries as $entry) {
                $amount = $amount->plus($entry->amount);
            }

            return ['debit' => $first->debit_account, 'credit' => $first->credit_account, 'amount' => Format::money($amount)];
        }

        $document->loadMissing(['lines.item.valuation', 'lines.fromLocation', 'lines.toLocation']);
        $line = $document->lines->first();
        $item = $line?->item;

        if ($line === null || $item === null || $document->status !== DocumentStatus::Draft && $document->status !== DocumentStatus::ForApproval) {
            return null;
        }

        $inbound = ! ($line->fromLocation?->holdsStock() ?? false) && ($line->toLocation?->holdsStock() ?? false);
        $outbound = ($line->fromLocation?->holdsStock() ?? false) && ! ($line->toLocation?->holdsStock() ?? false);

        if (! $inbound && ! $outbound) {
            return null;
        }

        $other = match ($document->doc_type) {
            DocumentType::Receipt, DocumentType::VendorReturn => AccountRole::Grni,
            DocumentType::Delivery => AccountRole::Cogs,
            DocumentType::Scrap => AccountRole::Loss,
            DocumentType::OpeningBalance => AccountRole::OpeningBalance,
            default => AccountRole::Adjustment,
        };
        $inventory = $this->accounts->code($item, AccountRole::Inventory);
        $otherCode = $this->accounts->code($item, $other);
        $amount = BigDecimal::zero();

        foreach ($document->lines as $each) {
            $amount = $amount->plus(match (true) {
                $this->usesItemCost($document, $each) && $each->item !== null => BigDecimal::of($each->qty_base)->multipliedBy($this->posting->fallbackUnitCost($each->item)),
                $each->unit_cost !== null && $document->doc_type->takesUnitCost() => BigDecimal::of($each->qty)->multipliedBy($each->unit_cost),
                default => BigDecimal::of($each->qty_base)->multipliedBy($each->item->valuation->average_cost ?? '0'),
            });
        }

        return [
            'debit' => $inbound ? $inventory : $otherCode,
            'credit' => $inbound ? $otherCode : $inventory,
            'amount' => Format::money($amount),
        ];
    }

    /** Stock enters from outside with a blank unit cost: posting falls back to the item cost. */
    private function usesItemCost(StockDocument $document, StockDocumentLine $line): bool
    {
        return $document->doc_type->unitCostIsOptional()
            && $line->unit_cost === null
            && ! ($line->fromLocation?->holdsStock() ?? true)
            && ($line->toLocation?->holdsStock() ?? false);
    }

    /** @return list<array{ok: bool, message: string}> */
    private function checks(StockDocument $document, User $user, InventorySetting $settings): array
    {
        if (! in_array($document->status, [DocumentStatus::Draft, DocumentStatus::ForApproval], true)) {
            return [];
        }

        $checks = [];
        $problems = $this->lineRules->problems($document);

        foreach ($problems as $message) {
            $checks[] = ['ok' => false, 'message' => $message];
        }

        if ($problems === []) {
            $checks[] = ['ok' => true, 'message' => 'Every line is complete.'];
        }

        try {
            $this->posting->assertPostingDate($document->posting_date, $user, $settings);
            $checks[] = ['ok' => true, 'message' => 'The posting date is open.'];
        } catch (InventoryException $exception) {
            $checks[] = ['ok' => false, 'message' => $exception->getMessage()];
        }

        $short = $this->shortages($document);

        foreach ($short as $message) {
            $checks[] = ['ok' => false, 'message' => $message];
        }

        if ($short === [] && $document->lines->contains(fn (StockDocumentLine $line): bool => $line->fromLocation?->holdsStock() ?? false)) {
            $checks[] = ['ok' => true, 'message' => 'Stock is available for every line.'];
        }

        if ($document->doc_type->unitCostIsOptional()) {
            $missing = $document->lines->filter(fn (StockDocumentLine $line): bool => $this->usesItemCost($document, $line))->count();

            if ($missing > 0) {
                $checks[] = ['ok' => true, 'warning' => true, 'message' => "Unit cost missing on {$missing} line(s); current item cost will be used"];
            }
        }

        if ($document->doc_type->needsApproval($settings)) {
            $checks[] = ['ok' => true, 'message' => 'Needs approval by someone other than the creator.'];
        }

        return $checks;
    }

    /**
     * Read-only availability preview (posting re-checks on locked rows).
     *
     * @return list<string>
     */
    private function shortages(StockDocument $document): array
    {
        $messages = [];
        $needed = [];

        foreach ($document->lines as $line) {
            if (! ($line->fromLocation?->holdsStock() ?? false) || $line->item === null) {
                continue;
            }

            $key = $line->item_id.':'.$line->from_location_id.':'.($line->lot_id ?? 0);
            $needed[$key] = [$line, ($needed[$key][1] ?? BigDecimal::zero())->plus($line->qty_base)];
        }

        foreach ($needed as [$line, $qty]) {
            $balance = StockBalance::query()->with(['location', 'lot'])
                ->where('item_id', $line->item_id)
                ->where('location_id', $line->from_location_id)
                ->where('lot_key', $line->lot_id ?? 0)
                ->first();
            $available = $balance === null ? BigDecimal::zero() : ($document->doc_type->requiresReleasedStock()
                ? $this->figures->available($balance)
                : BigDecimal::of($balance->qty_on_hand)->minus($balance->qty_reserved));

            if ($available->isLessThan($qty)) {
                $precision = $line->item?->baseUom->rounding_precision ?? 4;
                $messages[] = "Only {$this->qtyText($available, $precision)} {$line->item?->baseUom?->symbol} of {$line->item?->sku} available in {$line->fromLocation?->code}; {$this->qtyText($qty, $precision)} needed.";
            }
        }

        return $messages;
    }

    private function qtyText(BigDecimal $qty, int $precision): string
    {
        return Format::qty($qty->isNegative() ? BigDecimal::zero() : $qty, $precision);
    }

    /** @return array<int, array{at: string|null, user: string, description: string}> */
    private function activity(StockDocument $document): array
    {
        return ActivityLog::query()
            ->generalEvents()
            ->with('user:id,name')
            ->where('subject_type', $document->getMorphClass())
            ->where('subject_id', $document->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (ActivityLog $entry): array => [
                'at' => $entry->created_at?->toIso8601String(),
                'user' => $this->userName($entry->user),
                'description' => $entry->description,
            ])->values()->all();
    }

    /** @return array{update: bool, submit: bool, approve: bool, post: bool, cancel: bool, reverse: bool, receive: bool} */
    private function abilities(?StockDocument $document, InventorySetting $settings): array
    {
        if ($document === null) {
            $create = Gate::allows('create', StockDocument::class);

            return ['update' => $create, 'submit' => false, 'approve' => false, 'post' => false, 'cancel' => false, 'reverse' => false, 'receive' => false];
        }

        $status = $document->status;
        $needsApproval = $document->doc_type->needsApproval($settings);

        return [
            'update' => $status === DocumentStatus::Draft && Gate::allows('update', $document),
            'submit' => $status === DocumentStatus::Draft && $needsApproval && Gate::allows('submit', $document),
            'approve' => $status === DocumentStatus::ForApproval && Gate::allows('approve', $document),
            'post' => $status === DocumentStatus::Draft && ! $needsApproval && Gate::allows('post', $document),
            'cancel' => in_array($status, [DocumentStatus::Draft, DocumentStatus::ForApproval], true) && Gate::allows('cancel', $document),
            'reverse' => $status === DocumentStatus::Posted && $document->reversed_by_id === null && $document->reversal_of_id === null && Gate::allows('reverse', $document),
            'receive' => $status === DocumentStatus::InTransit && Gate::allows('receive', $document),
        ];
    }
}
