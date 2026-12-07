<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Http\Requests\Inventory\SaveItemRequest;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Inventory\Format;
use App\Inventory\StockFigures;
use App\Inventory\Valuation\StandardCostService;
use App\Manufacturing\BomService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\ReorderRule;
use App\Models\StockMove;
use App\Models\Uom;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ItemController extends Controller
{
    use InventoryPages;

    private const array AUDITED = [
        'sku', 'name', 'type', 'item_class', 'category_id', 'base_uom_id', 'tracking', 'costing_method', 'standard_cost', 'status',
    ];

    public function __construct(
        private readonly StockFigures $figures,
        private readonly StandardCostService $standardCosts,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('viewAny', Item::class);

        $filters = $this->filters($request);
        $search = $this->searchScope($filters['search']);
        $items = Item::query()
            ->with(['category:id,name', 'baseUom:id,symbol,rounding_precision'])
            ->when($this->variantsOn(), fn (Builder $query) => $query->with(['family:id,code,name', 'attributeValues.itemAttribute']))
            ->tap($search)
            ->when($filters['class'] !== '', fn (Builder $query) => $query->where('item_class', $filters['class']))
            ->orderBy('sku')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($items->currentPage() > $items->lastPage()) {
            return to_route('inventory.items.index', [...$filters, 'page' => $items->lastPage()]);
        }

        $ids = array_map(fn (Item $item): int => $item->id, $items->items());
        $figures = $this->figures->forItems($ids);

        return Inertia::render('inventory/items/index', [
            'filters' => $filters,
            'classCounts' => $this->classCounts($search),
            'items' => $items->through(fn (Item $item): array => $this->listRow($item, $figures[$item->id])),
            'pageSizes' => $this->pageSizes,
        ]);
    }

    public function create(): Response
    {
        Gate::authorize('create', Item::class);

        return Inertia::render('inventory/items/show', [
            'item' => null,
            'options' => $this->options(),
            'onHandByLocation' => [],
            'totals' => null,
            'valuation' => null,
            'reorderRule' => null,
            'stockCard' => null,
            'bom' => null,
            'family' => null,
        ]);
    }

    public function store(SaveItemRequest $request): RedirectResponse
    {
        $data = $this->writableData($request);
        $item = new Item($data);
        $item->company_id = Company::current()->id;
        $item->created_by = $this->actorId($request);
        $item->save();

        ActivityLogger::record('item.created', $item, "Created item {$item->sku}.", ['after' => $this->auditSnapshot($item)]);
        Inertia::flash('message', 'Item created.');

        return to_route('inventory.items.show', $item);
    }

    public function show(Item $item): Response
    {
        Gate::authorize('view', $item);

        $item->load(['baseUom', 'valuation']);
        $costs = $this->canSeeCosts();
        $precision = $item->baseUom->rounding_precision ?? 4;
        $uom = $item->baseUom->symbol ?? '';
        $balances = $this->figures->balances()->with(['location', 'lot'])->where('item_id', $item->id)->get();
        $totals = $this->figures->sum($balances);
        $byLocation = [];

        foreach ($balances->groupBy('location_id') as $group) {
            $location = $group->first()?->location;
            $byLocation[] = [
                'location' => $this->locationLabel($location),
                'qty' => Format::qty($this->figures->sum($group)['on_hand'], $precision),
            ];
        }

        $rule = ReorderRule::query()->with('warehouse:id,code,name')->where('item_id', $item->id)->orderBy('id')->first();

        return Inertia::render('inventory/items/show', [
            'item' => $this->itemDetails($item, $costs),
            'options' => $this->options(),
            'onHandByLocation' => $byLocation,
            'totals' => [
                'on_hand' => Format::qty($totals['on_hand'], $precision),
                'reserved' => Format::qty($totals['reserved'], $precision),
                'available' => Format::qty($totals['available'], $precision),
                'uom' => $uom,
            ],
            'valuation' => $costs ? [
                'average_cost' => Format::cost($item->valuation->average_cost ?? $item->average_cost),
                'stock_value' => Format::money($item->valuation->total_value ?? '0'),
            ] : null,
            'reorderRule' => $rule === null ? null : [
                'warehouse' => $rule->warehouse->code ?? '',
                'min_qty' => Format::qty($rule->min_qty, $precision),
                'max_qty' => Format::qty($rule->max_qty, $precision),
                'multiple' => Format::qty($rule->multiple, $precision),
                'safety_stock' => Format::qty($rule->safety_stock, $precision),
                'replenish_by' => $rule->replenish_by->value,
            ],
            'stockCard' => $this->stockCard($item, $totals['on_hand'], $precision, $costs),
            'bom' => $this->bomSummary($item),
            'family' => $this->familySummary($item),
        ]);
    }

    private function variantsOn(): bool
    {
        return InventorySetting::current()->enabled(Feature::Variants);
    }

    /** @return array{id: int, code: string, name: string, variant_label: string|null}|null */
    private function familySummary(Item $item): ?array
    {
        if ($item->family_id === null || ! $this->variantsOn()) {
            return null;
        }

        $item->load(['family:id,code,name', 'attributeValues.itemAttribute']);

        return $item->family === null ? null : [
            'id' => $item->family->id,
            'code' => $item->family->code,
            'name' => $item->family->name,
            'variant_label' => $item->variantLabel(),
        ];
    }

    /**
     * Active BOM of the item (Phase 3), when manufacturing is on and the user may see it.
     *
     * @return array{id: int, code: string, version: int, output_qty: string, uom: string}|null
     */
    private function bomSummary(Item $item): ?array
    {
        if (! InventorySetting::current()->enabled(Feature::Manufacturing) || ! Gate::allows('manufacturing.view')) {
            return null;
        }

        $bom = BomService::activeFor($item->id)?->load('outputUom');

        return $bom === null ? null : [
            'id' => $bom->id,
            'code' => $bom->code,
            'version' => $bom->version,
            'output_qty' => Format::qty($bom->output_qty, $bom->outputUom->rounding_precision ?? 4),
            'uom' => $bom->outputUom->symbol ?? '',
        ];
    }

    public function update(SaveItemRequest $request, Item $item): RedirectResponse
    {
        DB::transaction(function () use ($request, $item): void {
            $item = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditSnapshot($item);
            $oldStandard = $item->standard_cost;
            $item->fill($this->writableData($request));
            $item->updated_by = $this->actorId($request);
            $item->save();

            // Phase 4A: a new standard cost revalues the stock of a standard cost item (journal vs 5189).
            $actor = $request->user();

            if ($item->wasChanged('standard_cost') && $actor instanceof User) {
                $this->standardCosts->revalue($item, $oldStandard, $actor);
            }

            $after = $this->auditSnapshot($item);

            if ($before !== $after) {
                ActivityLogger::record('item.updated', $item, "Updated item {$item->sku}.", ['before' => $before, 'after' => $after]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Item saved.');

        return to_route('inventory.items.show', $item);
    }

    public function archive(Request $request, Item $item): RedirectResponse
    {
        Gate::authorize('archive', $item);

        DB::transaction(function () use ($request, $item): void {
            $item = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();

            if (! $this->figures->forItems([$item->id])[$item->id]['on_hand']->isZero()) {
                throw ValidationException::withMessages(['item' => 'Move or adjust out the remaining stock before archiving this item.']);
            }

            $item->status = RecordStatus::Archived;
            $item->updated_by = $this->actorId($request);
            $item->save();
            ActivityLogger::record('item.archived', $item, "Archived item {$item->sku}.");
        }, attempts: 3);

        Inertia::flash('message', 'Item archived.');

        return to_route('inventory.items.show', $item);
    }

    /** @return array{search: string, class: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $page = $this->pageFilters($request);
        $class = ItemClass::tryFrom($this->queryString($request, 'class'));

        return ['search' => $page['search'], 'class' => $class->value ?? '', 'per_page' => $page['per_page'], 'page' => $page['page']];
    }

    /** @return \Closure(Builder<Item>): void */
    private function searchScope(string $search): \Closure
    {
        return function (Builder $query) use ($search): void {
            $query->where('company_id', Company::current()->id);

            if ($search !== '') {
                $pattern = '%'.$search.'%';
                $query->where(fn (Builder $query) => $query
                    ->whereLike('sku', $pattern)
                    ->orWhereLike('name', $pattern)
                    ->orWhereLike('barcode', $pattern));
            }
        };
    }

    /**
     * @param  \Closure(Builder<Item>): void  $search
     * @return list<array{value: string, label: string, count: int}>
     */
    private function classCounts(\Closure $search): array
    {
        $counts = Item::query()->tap($search)
            ->selectRaw('item_class, count(*) as aggregate')
            ->groupBy('item_class')
            ->pluck('aggregate', 'item_class');
        $rows = [['value' => '', 'label' => 'All', 'count' => (int) $counts->sum()]];

        foreach (ItemClass::cases() as $class) {
            $rows[] = ['value' => $class->value, 'label' => $class->label(), 'count' => (int) ($counts[$class->value] ?? 0)];
        }

        return $rows;
    }

    /**
     * @param  array{on_hand: BigDecimal, reserved: BigDecimal, available: BigDecimal, value: BigDecimal}  $figures
     * @return array<string, mixed>
     */
    private function listRow(Item $item, array $figures): array
    {
        $precision = $item->baseUom->rounding_precision ?? 4;

        return [
            'id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'category' => $item->category?->name,
            'item_class_label' => $item->item_class->label(),
            'base_uom' => $item->baseUom->symbol ?? '',
            'tracking_label' => $item->tracking->label(),
            'costing_label' => $item->costing_method->label(),
            'on_hand' => Format::qty($figures['on_hand'], $precision),
            'available' => Format::qty($figures['available'], $precision),
            'status' => $item->status->value,
            'family' => $this->variantsOn() && $item->family !== null ? ['id' => $item->family->id, 'name' => $item->family->name] : null,
            'variant_label' => $this->variantsOn() ? $item->variantLabel() : null,
        ];
    }

    /** @return array<string, mixed> */
    private function itemDetails(Item $item, bool $costs): array
    {
        return [
            'id' => $item->id,
            'sku' => $item->sku,
            'name' => $item->name,
            'description' => $item->description,
            'type' => $item->type->value,
            'item_class' => $item->item_class->value,
            'category_id' => $item->category_id,
            'base_uom_id' => $item->base_uom_id,
            'purchase_uom_id' => $item->purchase_uom_id,
            'sales_uom_id' => $item->sales_uom_id,
            'tracking' => $item->tracking->value,
            'has_expiry' => $item->has_expiry,
            'shelf_life_days' => $item->shelf_life_days,
            'expiry_alert_days' => $item->expiry_alert_days,
            'removal_strategy' => $item->removal_strategy->value,
            'costing_method' => $item->costing_method->value,
            'standard_cost' => $costs ? Format::raw($item->standard_cost) : null,
            'is_purchasable' => $item->is_purchasable,
            'is_sellable' => $item->is_sellable,
            'is_manufactured' => $item->is_manufactured,
            'qc_required' => $item->qc_required,
            'barcode' => $item->barcode,
            'status' => $item->status->value,
            'locks' => [
                'base_uom' => $item->base_uom_locked_at !== null,
                'costing' => $item->costing_locked_at !== null,
                'tracking' => $item->costing_locked_at !== null,
            ],
        ];
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function options(): array
    {
        $companyId = Company::current()->id;
        $enum = fn (array $cases): array => array_map(fn ($case): array => ['value' => $case->value, 'label' => $case->label()], $cases);

        return [
            'categories' => ItemCategory::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('name')->get()
                ->map(fn (ItemCategory $category): array => ['id' => $category->id, 'code' => $category->code, 'name' => $category->name])->values()->all(),
            'uoms' => Uom::query()->with('category:id,name')->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('category_id')->orderBy('symbol')->get()
                ->map(fn (Uom $uom): array => ['id' => $uom->id, 'symbol' => $uom->symbol, 'name' => $uom->name, 'category' => $uom->category->name ?? ''])->values()->all(),
            'itemTypes' => $enum(ItemType::cases()),
            'itemClasses' => $enum(ItemClass::cases()),
            'trackings' => $enum(Tracking::cases()),
            'costingMethods' => array_map(fn (CostingMethod $method): array => [
                'value' => $method->value, 'label' => $method->label(), 'available' => $method->isSelectableForItems(),
            ], CostingMethod::cases()),
            'removalStrategies' => $enum(RemovalStrategy::cases()),
        ];
    }

    /**
     * Latest 50 movements, oldest first, with a running item total. Transfers show as an out row and an in row.
     *
     * @return array{opening: array{date: string|null, balance: string, unit_cost: string|null}, rows: list<array<string, mixed>>}
     */
    private function stockCard(Item $item, BigDecimal $onHand, int $precision, bool $costs): array
    {
        $moves = StockMove::query()
            ->with(['document:id,number', 'lot:id,lot_no', 'fromLocation', 'toLocation'])
            ->where('item_id', $item->id)
            ->orderByDesc('posted_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->reverse()
            ->values();

        $entries = [];
        $net = BigDecimal::zero();

        foreach ($moves as $move) {
            $qty = BigDecimal::of($move->qty_base);
            $legs = [];

            if ($move->fromLocation?->holdsStock()) {
                $legs[] = ['location' => $move->fromLocation, 'in' => null, 'out' => $qty];
                $net = $net->minus($qty);
            }

            if ($move->toLocation?->holdsStock()) {
                $legs[] = ['location' => $move->toLocation, 'in' => $qty, 'out' => null];
                $net = $net->plus($qty);
            }

            foreach ($legs as $leg) {
                $entries[] = [$move, $leg];
            }
        }

        $balance = $onHand->minus($net);
        $opening = [
            'date' => $moves->first()?->posted_at->toDateString(),
            'balance' => Format::qty($balance, $precision),
            'unit_cost' => null,
        ];
        $rows = [];

        foreach ($entries as [$move, $leg]) {
            $balance = $balance->plus($leg['in'] ?? BigDecimal::zero())->minus($leg['out'] ?? BigDecimal::zero());
            $rows[] = [
                'date' => $move->posted_at->toDateString(),
                'document_number' => $move->document->number ?? '',
                'document_id' => $move->document_id,
                'lot' => $move->lot?->lot_no,
                'location' => $this->locationLabel($leg['location']),
                'in' => $leg['in'] === null ? null : Format::qty($leg['in'], $precision),
                'out' => $leg['out'] === null ? null : Format::qty($leg['out'], $precision),
                'balance' => Format::qty($balance, $precision),
                'unit_cost' => $costs ? Format::cost($move->unit_cost) : null,
                'is_reversal' => $move->reversal_of_id !== null,
            ];
        }

        return ['opening' => $opening, 'rows' => $rows];
    }

    /** @return array<string, mixed> */
    private function writableData(SaveItemRequest $request): array
    {
        $data = $request->itemData();

        if (! $this->canSeeCosts()) {
            unset($data['standard_cost']);
        }

        return $data;
    }

    private function actorId(Request $request): ?int
    {
        $user = $request->user();

        return $user instanceof User ? $user->id : null;
    }

    /** @return array<string, mixed> */
    private function auditSnapshot(Item $item): array
    {
        $snapshot = [];

        foreach (self::AUDITED as $field) {
            $value = $item->getAttribute($field);
            $snapshot[$field] = $value instanceof \BackedEnum ? $value->value : $value;
        }

        return $snapshot;
    }
}
