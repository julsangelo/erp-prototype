<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\ReplenishmentService;
use App\Models\Company;
use App\Models\Warehouse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ReplenishmentController extends Controller
{
    use InventoryPages;

    /** Built by the Purchasing module; the bulk action is hidden until the class exists. */
    public const string PURCHASE_REQUESTS = 'App\\Purchasing\\PurchaseRequestService';

    public function __construct(private readonly ReplenishmentService $replenishment) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.items.view');

        $warehouses = Warehouse::query()->where('company_id', Company::current()->id)->where('status', RecordStatus::Active)->orderBy('code')->get(['id', 'code', 'name']);
        $warehouseId = $this->queryInt($request, 'warehouse');
        $warehouseId = $warehouses->contains('id', $warehouseId) ? $warehouseId : $warehouses->first()?->id;
        $filter = in_array($request->query('source'), ['buy', 'make'], true) ? (string) $request->query('source') : 'all';
        $rows = $warehouseId === null ? [] : $this->replenishment->suggestions($warehouseId);
        $buy = count(array_filter($rows, fn (array $row): bool => ! ReplenishmentService::isMake($row['rule'])));
        $make = count($rows) - $buy;
        $rows = array_values(array_filter($rows, fn (array $row): bool => match ($filter) {
            'buy' => ! ReplenishmentService::isMake($row['rule']),
            'make' => ReplenishmentService::isMake($row['rule']),
            default => true,
        }));

        return Inertia::render('inventory/replenishment/index', [
            'filters' => ['warehouse' => $warehouseId, 'source' => $filter],
            'warehouses' => $warehouses,
            'sourceCounts' => ['all' => $buy + $make, 'buy' => $buy, 'make' => $make],
            'rows' => array_map(function (array $row): array {
                $rule = $row['rule'];
                $precision = $rule->item->baseUom->rounding_precision ?? 4;
                $uom = $rule->item->baseUom->symbol ?? '';

                return [
                    'rule_id' => $rule->id,
                    'item_id' => $rule->item_id,
                    'sku' => $rule->item->sku ?? '',
                    'item' => $rule->item->name ?? '',
                    'uom' => $uom,
                    'on_hand' => Format::qty($row['on_hand'], $precision),
                    'incoming' => Format::qty($row['incoming'], $precision),
                    'reserved' => Format::qty($row['reserved'], $precision),
                    'projected' => Format::qty($row['projected'], $precision),
                    'min' => Format::qty($rule->min_qty, $precision),
                    'max' => Format::qty($rule->max_qty, $precision),
                    'suggested' => Format::qty($row['suggested'], $precision),
                    'suggested_raw' => Format::raw($row['suggested']),
                    'source' => ReplenishmentService::isMake($rule) ? 'make' : 'buy',
                ];
            }, $rows),
            'can' => [
                'purchase' => class_exists(self::PURCHASE_REQUESTS) && Gate::allows('purchasing.requests.manage'),
                'produce' => false,
            ],
        ]);
    }

    public function purchaseRequest(Request $request): RedirectResponse
    {
        Gate::authorize('purchasing.requests.manage');
        abort_unless(class_exists(self::PURCHASE_REQUESTS), 404);

        $data = $request->validate([
            'rule_ids' => ['required', 'array', 'min:1'],
            'rule_ids.*' => ['integer'],
        ]);
        $suggestions = collect($this->replenishment->suggestions())
            ->filter(fn (array $row): bool => in_array($row['rule']->id, $data['rule_ids'], true) && ! ReplenishmentService::isMake($row['rule']));
        $lines = $suggestions->map(fn (array $row): array => [
            'item_id' => $row['rule']->item_id,
            'warehouse_id' => $row['rule']->warehouse_id,
            'qty' => Format::raw($row['suggested']),
            'uom_id' => $row['rule']->item?->base_uom_id,
        ])->values()->all();

        if ($lines !== []) {
            app(self::PURCHASE_REQUESTS)->createFromSuggestions($lines, 'replenishment');
        }

        Inertia::flash('message', count($lines).' purchase request line(s) created.');
        $first = $suggestions->first();

        return to_route('inventory.replenishment.index', ['warehouse' => $first !== null ? $first['rule']->warehouse_id : null]);
    }
}
