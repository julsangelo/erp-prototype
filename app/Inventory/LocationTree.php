<?php

namespace App\Inventory;

use App\Models\Location;
use App\Models\StockBalance;
use App\Models\StockMove;
use App\Models\Warehouse;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Warehouse → zone → bin tree. Location codes are full paths built from the warehouse code and each
 * ancestor's last segment (VAL/RM/A-01); they become permanent once any move touches the location.
 */
class LocationTree
{
    /** Last path segment of a code: "VAL/RM/A-01" → "A-01". */
    public static function segment(string $code): string
    {
        return Str::afterLast($code, '/');
    }

    /** Full code of a location with this segment under $parent (or directly under the warehouse). */
    public static function path(Warehouse $warehouse, ?Location $parent, string $segment): string
    {
        return ($parent === null ? $warehouse->code : $parent->code).'/'.$segment;
    }

    /**
     * Ids of the location and everything below it.
     *
     * @return list<int>
     */
    public function subtreeIds(Location $location): array
    {
        $ids = [$location->id];
        $frontier = [$location->id];

        while ($frontier !== []) {
            $frontier = Location::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $frontier = array_values(array_diff($frontier, $ids));
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    /** @param  array<int, int>  $locationIds */
    public function hasMoves(array $locationIds): bool
    {
        if ($locationIds === []) {
            return false;
        }

        return StockMove::query()
            ->where(fn ($query) => $query->whereIn('from_location_id', $locationIds)->orWhereIn('to_location_id', $locationIds))
            ->exists();
    }

    /** @param  array<int, int>  $locationIds */
    public function hasStock(array $locationIds): bool
    {
        if ($locationIds === []) {
            return false;
        }

        return StockBalance::query()->whereIn('location_id', $locationIds)->where('qty_on_hand', '!=', 0)->exists();
    }

    /**
     * Ids of locations that have at least one move (code locked).
     *
     * @param  array<int, int>  $locationIds
     * @return Collection<int, int>
     */
    public function movedIds(array $locationIds): Collection
    {
        if ($locationIds === []) {
            return collect();
        }

        $from = StockMove::query()->whereIn('from_location_id', $locationIds)->distinct()->pluck('from_location_id');
        $to = StockMove::query()->whereIn('to_location_id', $locationIds)->distinct()->pluck('to_location_id');

        return $from->merge($to)->map(fn ($id): int => (int) $id)->unique()->values();
    }

    /**
     * Rebuild the codes of every descendant of $location from its (new) code. Returns old code => new code.
     *
     * @return array<string, string>
     */
    public function cascadeCodes(Location $location): array
    {
        $changes = [];

        foreach (Location::query()->where('parent_id', $location->id)->orderBy('id')->get() as $child) {
            $code = $location->code.'/'.self::segment($child->code);

            if ($code !== $child->code) {
                $changes[$child->code] = $code;
                $child->code = $code;
                $child->save();
            }

            $changes += $this->cascadeCodes($child);
        }

        return $changes;
    }
}
