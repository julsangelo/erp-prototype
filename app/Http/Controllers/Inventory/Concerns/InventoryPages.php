<?php

namespace App\Http\Controllers\Inventory\Concerns;

use App\Models\Location;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Shared helpers of the inventory pages: paging filters, cost visibility and location labels.
 */
trait InventoryPages
{
    /** @var list<int> */
    private array $pageSizes = [10, 20, 30, 40, 50];

    /** @return array{search: string, per_page: int, page: int} */
    private function pageFilters(Request $request): array
    {
        $search = $request->query('search');
        $pageSize = filter_var($request->query('per_page'), FILTER_VALIDATE_INT);
        $page = filter_var($request->query('page'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1_000_000],
        ]);

        return [
            'search' => is_string($search) ? Str::substr(trim($search), 0, 100) : '',
            'per_page' => in_array($pageSize, $this->pageSizes, true) ? $pageSize : $this->pageSizes[0],
            'page' => $page ?: 1,
        ];
    }

    private function queryString(Request $request, string $key): string
    {
        $value = $request->query($key);

        return is_string($value) ? Str::substr(trim($value), 0, 100) : '';
    }

    private function queryInt(Request $request, string $key): ?int
    {
        $value = filter_var($request->query($key), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $value === false ? null : $value;
    }

    private function queryDate(Request $request, string $key): string
    {
        $value = $this->queryString($request, $key);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    private function canSeeCosts(): bool
    {
        return Gate::allows('inventory.costs.view');
    }

    /** Virtual locations read as their name ("Supplier"), warehouse locations as their code path. */
    private function locationLabel(?Location $location): string
    {
        if ($location === null) {
            return '—';
        }

        if ($location->isSubcontractor()) {
            return "{$location->code} (at subcontractor)";
        }

        return $location->is_system ? $location->name : $location->code;
    }

    private function userName(?User $user): string
    {
        return $user->name ?? '—';
    }
}
