<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Format;
use App\Inventory\StockFigures;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\StockBalance;
use App\Models\Warehouse;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Stock on hand, grouped by location (item × location), by item, or by lot (one row per balance).
 */
class StockController extends Controller
{
    use InventoryPages;

    private const array VIEWS = ['location' => 'By location', 'item' => 'By item', 'lot' => 'By lot'];

    public function __construct(private readonly StockFigures $figures) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('inventory.items.view');

        $filters = $this->filters($request);
        $costs = $this->canSeeCosts();
        $balances = $this->filteredBalances($filters);
        $groupColumns = match ($filters['view']) {
            'item' => ['stock_balances.item_id'],
            'lot' => ['stock_balances.item_id', 'stock_balances.location_id', 'stock_balances.lot_key'],
            default => ['stock_balances.item_id', 'stock_balances.location_id'],
        };

        $groups = (clone $balances)
            ->join('items', 'items.id', '=', 'stock_balances.item_id')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->select($groupColumns)
            ->groupBy([...$groupColumns, 'items.sku', ...($filters['view'] === 'item' ? [] : ['locations.code'])])
            ->orderBy('items.sku')
            ->when($filters['view'] !== 'item', fn (Builder $query) => $query->orderBy('locations.code'))
            ->when($filters['view'] === 'lot', fn (Builder $query) => $query->orderBy('stock_balances.lot_key'))
            ->toBase()
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($groups->currentPage() > $groups->lastPage()) {
            return to_route('inventory.stock.index', [...$filters, 'page' => $groups->lastPage()]);
        }

        $pageBalances = (clone $balances)
            ->with(['item.baseUom', 'location', 'lot'])
            ->where(function (Builder $query) use ($groups, $filters): void {
                foreach ($groups->items() as $group) {
                    $query->orWhere(function (Builder $tuple) use ($group, $filters): void {
                        $tuple->where('stock_balances.item_id', $group->item_id);

                        if ($filters['view'] !== 'item') {
                            $tuple->where('stock_balances.location_id', $group->location_id);
                        }

                        if ($filters['view'] === 'lot') {
                            $tuple->where('stock_balances.lot_key', $group->lot_key);
                        }
                    });
                }
            })
            ->get();

        $rows = [];

        foreach ($groups->items() as $group) {
            $matching = $pageBalances->filter(fn (StockBalance $balance): bool => $balance->item_id === (int) $group->item_id
                && ($filters['view'] === 'item' || $balance->location_id === (int) $group->location_id)
                && ($filters['view'] !== 'lot' || $balance->lot_key === (int) $group->lot_key));
            $rows[] = $this->row($matching->values()->all(), $filters['view'], $costs);
        }

        return Inertia::render('inventory/stock/index', [
            'filters' => $filters,
            'views' => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label], array_keys(self::VIEWS), self::VIEWS),
            'warehouses' => Warehouse::query()->where('company_id', Company::current()->id)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (Warehouse $warehouse): array => ['id' => $warehouse->id, 'code' => $warehouse->code, 'name' => $warehouse->name])->values()->all(),
            'itemClasses' => array_map(fn (ItemClass $class): array => ['value' => $class->value, 'label' => $class->label()], ItemClass::cases()),
            'rows' => [
                'data' => $rows,
                'current_page' => $groups->currentPage(),
                'last_page' => $groups->lastPage(),
                'per_page' => $groups->perPage(),
                'total' => $groups->total(),
                'from' => $groups->firstItem(),
                'to' => $groups->lastItem(),
            ],
            'totalValue' => $costs ? Format::money($this->totalValue($balances)) : null,
            'showLotColumns' => InventorySetting::current()->enabled(Feature::Lots),
            'pageSizes' => $this->pageSizes,
        ]);
    }

    /**
     * @return array{view: string, warehouse: int|null, item_class: string, status: string, search: string, per_page: int, page: int}
     */
    private function filters(Request $request): array
    {
        $page = $this->pageFilters($request);
        $view = $this->queryString($request, 'view');
        $status = $this->queryString($request, 'status');

        return [
            'view' => array_key_exists($view, self::VIEWS) ? $view : 'location',
            'warehouse' => $this->queryInt($request, 'warehouse'),
            'item_class' => ItemClass::tryFrom($this->queryString($request, 'item_class'))->value ?? '',
            'status' => in_array($status, ['available', 'on_hold'], true) ? $status : '',
            'search' => $page['search'],
            'per_page' => $page['per_page'],
            'page' => $page['page'],
        ];
    }

    /**
     * @param  array{view: string, warehouse: int|null, item_class: string, status: string, search: string, per_page: int, page: int}  $filters
     * @return Builder<StockBalance>
     */
    private function filteredBalances(array $filters): Builder
    {
        $pattern = '%'.$filters['search'].'%';

        return $this->figures->balances()
            ->where('stock_balances.company_id', Company::current()->id)
            ->when($filters['warehouse'] !== null, fn (Builder $query) => $query->whereHas('location', fn (Builder $location) => $location->where('warehouse_id', $filters['warehouse'])))
            ->when($filters['item_class'] !== '', fn (Builder $query) => $query->whereHas('item', fn (Builder $item) => $item->where('item_class', $filters['item_class'])))
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereHas('item', fn (Builder $item) => $item->whereLike('sku', $pattern)->orWhereLike('name', $pattern))
                ->orWhereHas('lot', fn (Builder $lot) => $lot->whereLike('lot_no', $pattern))
                ->orWhereHas('location', fn (Builder $location) => $location->whereLike('code', $pattern))))
            ->when($filters['status'] === 'on_hold', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereHas('location', fn (Builder $location) => $location->where('is_quarantine', true))
                ->orWhereHas('lot', fn (Builder $lot) => $lot->where('qc_status', '!=', LotStatus::Released))))
            ->when($filters['status'] === 'available', fn (Builder $query) => $query
                ->whereHas('location', fn (Builder $location) => $location->where('is_quarantine', false)->where('type', '!=', LocationType::Subcontractor))
                ->whereDoesntHave('lot', fn (Builder $lot) => $lot->where('qc_status', '!=', LotStatus::Released)));
    }

    /**
     * @param  array<int, StockBalance>  $balances
     * @return array<string, string|null>
     */
    private function row(array $balances, string $view, bool $costs): array
    {
        $first = $balances[0] ?? null;
        $item = $first?->item;
        $precision = $item->baseUom->rounding_precision ?? 4;
        $uom = $item->baseUom->symbol ?? '';
        $sum = $this->figures->sum($balances);
        $status = match (true) {
            $view === 'lot' && $first !== null => $this->figures->status($first),
            $first !== null && collect($balances)->every(fn (StockBalance $balance): bool => $balance->location?->isSubcontractor() === true) => 'at_subcontractor',
            $sum['available']->isEqualTo($sum['on_hand']->minus($sum['reserved'])) => 'available',
            $sum['available']->isZero() => 'on_hold',
            default => 'partly_on_hold',
        };

        return [
            'item' => $item->name ?? '',
            'sku' => $item->sku ?? '',
            'location' => $view === 'item' ? 'All locations' : $this->locationLabel($first?->location),
            'lot' => $view === 'lot' ? $first?->lot?->lot_no : null,
            'expiry' => $view === 'lot' ? $first?->lot?->expiry_date?->toDateString() : null,
            'status' => $status,
            'uom' => $uom,
            'on_hand' => Format::qty($sum['on_hand'], $precision),
            'reserved' => Format::qty($sum['reserved'], $precision),
            'available' => Format::qty($sum['available'], $precision),
            'value' => $costs ? Format::money($sum['value']) : null,
        ];
    }

    /** @param  Builder<StockBalance>  $balances */
    private function totalValue(Builder $balances): BigDecimal
    {
        $total = BigDecimal::zero();

        foreach ((clone $balances)->pluck('value') as $value) {
            $total = $total->plus((string) $value);
        }

        return $total;
    }
}
