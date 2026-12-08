<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\SetupPages;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\LocationTree;
use App\Models\Company;
use App\Models\Location;
use App\Models\Warehouse;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Create, edit and deactivate warehouse locations. Locations are never deleted; system (virtual)
 * locations are read-only; the code is permanent once a move touched the location or anything below it.
 */
class LocationController extends Controller
{
    use SetupPages;

    public function __construct(private readonly LocationTree $tree) {}

    public function store(Request $request): RedirectResponse
    {
        $companyId = Company::current()->id;
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $companyId)],
            ...$this->rules($companyId),
        ]);

        $location = DB::transaction(function () use ($request, $data, $companyId): Location {
            $warehouse = Warehouse::query()->findOrFail((int) $data['warehouse_id']);

            if ($warehouse->status !== RecordStatus::Active) {
                $this->fail('warehouse_id', 'This warehouse is deactivated.');
            }

            $parent = $this->parent($warehouse, $data['parent_id'] ?? null, null);
            $code = LocationTree::path($warehouse, $parent, $this->code($data['code']));
            $this->assertCodeFree($companyId, $code, []);

            $location = new Location([
                'company_id' => $companyId,
                'warehouse_id' => $warehouse->id,
                'parent_id' => $parent?->id,
                'code' => $code,
                'name' => $this->text($data['name']),
                'type' => LocationType::from($this->text($data['type'])),
                'is_bin' => (bool) ($data['is_bin'] ?? false),
                'is_quarantine' => (bool) ($data['is_quarantine'] ?? false),
                'is_system' => false,
            ]);
            $location->created_by = $this->actorId($request);
            $location->save();

            ActivityLogger::record('location.created', $location, "Created location {$code}.", ['after' => $this->snapshot($location)]);

            return $location;
        }, attempts: 3);

        Inertia::flash('message', "Location {$location->code} created.");

        return to_route('inventory.warehouses.index');
    }

    public function update(Request $request, Location $location): RedirectResponse
    {
        $this->assertEditable($location);
        $companyId = Company::current()->id;
        $data = $request->validate($this->rules($companyId));

        DB::transaction(function () use ($request, $data, $location, $companyId): void {
            $location = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();
            $warehouse = Warehouse::query()->findOrFail($location->warehouse_id);
            $before = $this->snapshot($location);
            $subtree = $this->tree->subtreeIds($location);
            $parent = $this->parent($warehouse, $data['parent_id'] ?? null, $subtree);
            $code = LocationTree::path($warehouse, $parent, $this->code($data['code']));
            $type = LocationType::from($this->text($data['type']));
            $isBin = (bool) ($data['is_bin'] ?? false);
            $locked = $this->tree->hasMoves($subtree);

            if ($code !== $location->code) {
                if ($locked) {
                    $this->fail('code', 'Codes are permanent once a move is posted. Deactivate this location and create a new one instead.');
                }

                $this->assertCodeFree($companyId, $code, $subtree);
            }

            if ($type !== $location->type && $locked) {
                $this->fail('type', 'The type cannot change once a move is posted.');
            }

            if ($isBin && Location::query()->where('parent_id', $location->id)->exists()) {
                $this->fail('is_bin', 'A bin cannot contain other locations. Move or deactivate them first.');
            }

            $location->fill([
                'parent_id' => $parent?->id,
                'code' => $code,
                'name' => $this->text($data['name']),
                'type' => $type,
                'is_bin' => $isBin,
                'is_quarantine' => (bool) ($data['is_quarantine'] ?? false),
            ]);
            $location->updated_by = $this->actorId($request);
            $location->save();
            $renamed = $this->tree->cascadeCodes($location);
            $after = $this->snapshot($location);

            if ($before !== $after) {
                ActivityLogger::record('location.updated', $location, "Updated location {$location->code}.", array_filter([
                    'before' => $before,
                    'after' => $after,
                    'renamed_locations' => $renamed,
                ]));
            }
        }, attempts: 3);

        Inertia::flash('message', 'Location saved.');

        return to_route('inventory.warehouses.index');
    }

    public function deactivate(Request $request, Location $location): RedirectResponse
    {
        $this->assertEditable($location);

        DB::transaction(function () use ($request, $location): void {
            $location = Location::query()->whereKey($location->id)->lockForUpdate()->firstOrFail();

            if ($location->status === RecordStatus::Archived) {
                $this->fail('location', "{$location->code} is already deactivated.");
            }

            if (Location::query()->where('parent_id', $location->id)->where('status', RecordStatus::Active)->exists()) {
                $this->fail('location', 'Deactivate the locations inside it first.');
            }

            if ($this->tree->hasStock([$location->id])) {
                $this->fail('location', "Move the stock out of {$location->code} before deactivating it.");
            }

            $before = $this->snapshot($location);
            $location->status = RecordStatus::Archived;
            $location->updated_by = $this->actorId($request);
            $location->save();

            ActivityLogger::record('location.deactivated', $location, "Deactivated location {$location->code}.", [
                'before' => $before,
                'after' => $this->snapshot($location),
            ]);
        }, attempts: 3);

        Inertia::flash('message', 'Location deactivated.');

        return to_route('inventory.warehouses.index');
    }

    /** @return array<string, list<mixed>> */
    private function rules(int $companyId): array
    {
        return [
            'parent_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('company_id', $companyId)],
            'code' => ['required', 'string', 'max:30', 'regex:'.WarehouseController::CODE_PATTERN],
            'name' => ['required', 'string', 'max:255'],
            'type' => ['required', Rule::in([LocationType::Internal->value, LocationType::Transit->value])],
            'is_bin' => ['boolean'],
            'is_quarantine' => ['boolean'],
        ];
    }

    private function assertEditable(Location $location): void
    {
        if ($location->is_system) {
            $this->fail('location', 'System locations are read-only.');
        }

        if ($location->isSubcontractor()) {
            $this->fail('location', 'Subcontractor locations are managed from the supplier in Purchasing.');
        }
    }

    /**
     * @param  list<int>|null  $subtree  ids of the edited location and its descendants (cannot become the parent)
     */
    private function parent(Warehouse $warehouse, mixed $parentId, ?array $subtree): ?Location
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }

        $parent = Location::query()->find((int) $parentId);

        if ($parent === null || $parent->is_system || $parent->isSubcontractor() || $parent->warehouse_id !== $warehouse->id) {
            $this->fail('parent_id', "Choose a location in {$warehouse->code}.");
        }

        if ($subtree !== null && in_array($parent->id, $subtree, true)) {
            $this->fail('parent_id', 'A location cannot sit inside itself or one of its own locations.');
        }

        if ($parent->is_bin) {
            $this->fail('parent_id', "{$parent->code} is a bin and cannot contain other locations.");
        }

        if ($parent->status !== RecordStatus::Active) {
            $this->fail('parent_id', "{$parent->code} is deactivated.");
        }

        return $parent;
    }

    /**
     * @param  list<int>  $subtree
     */
    private function assertCodeFree(int $companyId, string $code, array $subtree): void
    {
        if (strlen($code) > 100) {
            $this->fail('code', 'The full code may not be longer than 100 characters.');
        }

        $taken = Location::query()
            ->where('company_id', $companyId)
            ->where(fn ($query) => $query->where('code', $code)->orWhere('code', 'like', $code.'/%'))
            ->whereNotIn('id', $subtree)
            ->exists();

        if ($taken) {
            $this->fail('code', "Code {$code} is already used.");
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Location $location): array
    {
        return [
            'code' => $location->code,
            'name' => $location->name,
            'parent_id' => $location->parent_id,
            'type' => $location->type->value,
            'is_bin' => $location->is_bin,
            'is_quarantine' => $location->is_quarantine,
            'status' => $location->status->value,
        ];
    }
}
