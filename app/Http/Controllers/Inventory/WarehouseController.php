<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\SetupPages;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\LocationTree;
use App\Models\Company;
use App\Models\Location;
use App\Models\StockBalance;
use App\Models\Warehouse;
use App\Models\Worksite;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Warehouses & locations: the warehouse → zone → bin tree and the read-only virtual locations.
 */
class WarehouseController extends Controller
{
    use SetupPages;

    public const string CODE_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9.-]*$/';

    public function __construct(private readonly LocationTree $tree) {}

    public function index(): Response
    {
        Gate::authorize('inventory.settings.manage');
        $companyId = Company::current()->id;
        $costs = Gate::allows('inventory.costs.view');

        $warehouses = Warehouse::query()->where('company_id', $companyId)->orderBy('code')->get();
        $locations = Location::query()->where('company_id', $companyId)->where('is_system', false)->orderBy('code')->get();
        $moved = $this->tree->movedIds($locations->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $stock = $this->stockByLocation($locations->pluck('id')->all());

        return Inertia::render('inventory/setup/warehouses', [
            'warehouses' => $warehouses->map(fn (Warehouse $warehouse): array => $this->warehouseRow($warehouse, $locations, $moved, $stock, $costs))->values()->all(),
            'worksites' => Worksite::query()->where('company_id', $companyId)->orderBy('code')
                ->get(['id', 'code', 'name']),
            'locations' => $this->treeRows($warehouses, $locations, $moved, $stock, $costs),
            'virtualLocations' => Location::query()
                ->where('company_id', $companyId)
                ->where('is_system', true)
                ->orderBy('id')
                ->get()
                ->map(fn (Location $location): array => [
                    'id' => $location->id,
                    'code' => $location->code,
                    'name' => $location->name,
                    'type_label' => $location->type->label(),
                ])->values()->all(),
            'types' => array_map(
                fn (LocationType $type): array => ['value' => $type->value, 'label' => $type->label()],
                [LocationType::Internal, LocationType::Transit],
            ),
            'canSeeCosts' => $costs,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:'.self::CODE_PATTERN, Rule::notIn(['V', 'v'])],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'worksite_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ], ['code.not_in' => 'V is reserved for the system locations.']);
        $companyId = Company::current()->id;
        $code = $this->code($data['code']);

        $warehouse = DB::transaction(function () use ($request, $data, $companyId, $code): Warehouse {
            if (Warehouse::query()->where('company_id', $companyId)->where('code', $code)->exists()) {
                $this->fail('code', "Warehouse code {$code} is already used.");
            }

            $warehouse = new Warehouse([
                'company_id' => $companyId,
                'code' => $code,
                'name' => $this->text($data['name']),
                'address' => $this->nullableText($data['address'] ?? null),
                'worksite_id' => $this->worksiteId($data['worksite_id'] ?? null, $companyId),
            ]);
            $warehouse->created_by = $this->actorId($request);
            $warehouse->save();

            ActivityLogger::record('warehouse.created', $warehouse, "Created warehouse {$code}.", ['after' => $this->snapshot($warehouse)]);

            return $warehouse;
        }, attempts: 3);

        Inertia::flash('message', "Warehouse {$warehouse->code} created.");

        return to_route('inventory.warehouses.index');
    }

    public function update(Request $request, Warehouse $warehouse): RedirectResponse
    {
        abort_if($warehouse->company_id !== Company::current()->id, 404);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:10', 'regex:'.self::CODE_PATTERN, Rule::notIn(['V', 'v'])],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'],
            'worksite_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'status' => ['required', Rule::enum(RecordStatus::class)],
        ], ['code.not_in' => 'V is reserved for the system locations.']);
        $code = $this->code($data['code']);
        $status = RecordStatus::from($this->text($data['status']));

        DB::transaction(function () use ($request, $data, $warehouse, $code, $status): void {
            $warehouse = Warehouse::query()->whereKey($warehouse->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($warehouse);
            $locationIds = Location::query()->where('warehouse_id', $warehouse->id)->pluck('id')->map(fn ($id): int => (int) $id)->all();

            if ($code !== $warehouse->code) {
                if (Warehouse::query()->where('company_id', $warehouse->company_id)->where('code', $code)->exists()) {
                    $this->fail('code', "Warehouse code {$code} is already used.");
                }

                if ($this->tree->hasMoves($locationIds)) {
                    $this->fail('code', 'Codes are permanent once a move is posted. Create a new warehouse instead.');
                }

                if (Location::query()->where('company_id', $warehouse->company_id)->where('code', 'like', $code.'/%')->whereNotIn('id', $locationIds)->exists()) {
                    $this->fail('code', "Location codes starting with {$code}/ already exist.");
                }
            }

            if ($status === RecordStatus::Archived && $warehouse->status === RecordStatus::Active && $this->tree->hasStock($locationIds)) {
                $this->fail('status', 'Move the stock out of this warehouse before deactivating it.');
            }

            $oldCode = $warehouse->code;
            $warehouse->fill([
                'code' => $code,
                'name' => $this->text($data['name']),
                'address' => $this->nullableText($data['address'] ?? null),
                'status' => $status,
            ]);
            if (array_key_exists('worksite_id', $data)) {
                $warehouse->worksite_id = $this->worksiteId($data['worksite_id'], $warehouse->company_id);
            }
            $warehouse->updated_by = $this->actorId($request);
            $warehouse->save();

            $renamed = [];

            if ($oldCode !== $code) {
                foreach (Location::query()->where('warehouse_id', $warehouse->id)->whereNull('parent_id')->get() as $top) {
                    $old = $top->code;
                    $top->code = LocationTree::path($warehouse, null, LocationTree::segment($top->code));
                    $top->save();
                    $renamed[$old] = $top->code;
                    $renamed += $this->tree->cascadeCodes($top);
                }
            }

            if ($status === RecordStatus::Archived) {
                Location::query()->where('warehouse_id', $warehouse->id)->update(['status' => RecordStatus::Archived->value]);
            }

            $after = $this->snapshot($warehouse);

            if ($before !== $after) {
                ActivityLogger::record('warehouse.updated', $warehouse, "Updated warehouse {$warehouse->code}.", array_filter([
                    'before' => $before,
                    'after' => $after,
                    'renamed_locations' => $renamed,
                ]));
            }
        }, attempts: 3);

        Inertia::flash('message', 'Warehouse saved.');

        return to_route('inventory.warehouses.index');
    }

    private function worksiteId(int|string|null $id, int $companyId): ?int
    {
        if ($id === null) {
            return null;
        }

        return Worksite::query()->where('company_id', $companyId)->findOrFail($id)->id;
    }

    /** @return array<string, mixed> */
    private function snapshot(Warehouse $warehouse): array
    {
        return [
            'code' => $warehouse->code,
            'name' => $warehouse->name,
            'address' => $warehouse->address,
            'worksite_id' => $warehouse->worksite_id,
            'status' => $warehouse->status->value,
        ];
    }

    /**
     * @param  array<int, mixed>  $locationIds
     * @return array<int, array{items: int, value: BigDecimal}>
     */
    private function stockByLocation(array $locationIds): array
    {
        $stock = [];

        foreach (StockBalance::query()->whereIn('location_id', $locationIds)->where('qty_on_hand', '!=', 0)->get() as $balance) {
            $entry = $stock[$balance->location_id] ?? ['items' => [], 'value' => BigDecimal::zero()];
            $entry['items'][$balance->item_id] = true;
            $entry['value'] = $entry['value']->plus($balance->value);
            $stock[$balance->location_id] = $entry;
        }

        return array_map(fn (array $entry): array => ['items' => count($entry['items']), 'value' => $entry['value']], $stock);
    }

    /**
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, int>  $moved
     * @param  array<int, array{items: int, value: BigDecimal}>  $stock
     * @return array<string, mixed>
     */
    private function warehouseRow(Warehouse $warehouse, Collection $locations, Collection $moved, array $stock, bool $costs): array
    {
        $own = $locations->where('warehouse_id', $warehouse->id);
        $value = BigDecimal::zero();
        $items = 0;

        foreach ($own as $location) {
            $value = $value->plus($stock[$location->id]['value'] ?? BigDecimal::zero());
            $items += $stock[$location->id]['items'] ?? 0;
        }

        return [
            'id' => $warehouse->id,
            'code' => $warehouse->code,
            'name' => $warehouse->name,
            'address' => $warehouse->address,
            'worksite_id' => $warehouse->worksite_id,
            'status' => $warehouse->status->value,
            'locked' => $own->contains(fn (Location $location): bool => $moved->contains($location->id)),
            'stock_lines' => $items,
            'value' => $costs ? Format::money($value) : null,
        ];
    }

    /**
     * Depth-first rows (warehouse children first by code) for the indented tree.
     *
     * @param  Collection<int, Warehouse>  $warehouses
     * @param  Collection<int, Location>  $locations
     * @param  Collection<int, int>  $moved
     * @param  array<int, array{items: int, value: BigDecimal}>  $stock
     * @return list<array<string, mixed>>
     */
    private function treeRows(Collection $warehouses, Collection $locations, Collection $moved, array $stock, bool $costs): array
    {
        $children = $locations->groupBy(fn (Location $location): string => $location->parent_id === null ? 'w'.$location->warehouse_id : 'l'.$location->parent_id);
        $rows = [];
        $walk = function (string $key, int $depth) use (&$walk, &$rows, $children, $moved, $stock, $costs): bool {
            $locked = false;

            foreach ($children->get($key, collect()) as $location) {
                $index = count($rows);
                $rows[] = [];
                $childLocked = $walk('l'.$location->id, $depth + 1);
                $selfLocked = $moved->contains($location->id);
                $locked = $locked || $selfLocked || $childLocked;
                $entry = $stock[$location->id] ?? null;
                $rows[$index] = [
                    'id' => $location->id,
                    'warehouse_id' => $location->warehouse_id,
                    'parent_id' => $location->parent_id,
                    'code' => $location->code,
                    'segment' => LocationTree::segment($location->code),
                    'name' => $location->name,
                    'type' => $location->type->value,
                    'type_label' => $location->type->label(),
                    'is_bin' => $location->is_bin,
                    'is_quarantine' => $location->is_quarantine,
                    'status' => $location->status->value,
                    'depth' => $depth,
                    'has_children' => $children->has('l'.$location->id),
                    // The code (and type) is locked when a move touched this location or anything below it.
                    'locked' => $selfLocked || $childLocked,
                    'stock_lines' => $entry['items'] ?? 0,
                    'value' => $costs && $entry !== null ? Format::money($entry['value']) : null,
                ];
            }

            return $locked;
        };

        foreach ($warehouses as $warehouse) {
            $walk('w'.$warehouse->id, 1);
        }

        return $rows;
    }
}
