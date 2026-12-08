<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\Planning\LotSizing;
use App\Inventory\Planning\MaterialPlanningService;
use App\Inventory\Planning\PlannedOrderType;
use App\Inventory\Planning\PlanningEngine;
use App\Manufacturing\Enums\BomStatus;
use App\Models\Bom;
use App\Models\Company;
use App\Models\DemandForecast;
use App\Models\Item;
use App\Models\MrpBucket;
use App\Models\MrpPlannedOrder;
use App\Models\MrpRun;
use App\Models\ProductionOrder;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class MaterialPlanningController extends Controller
{
    use InventoryPages;

    private const int FORECAST_WEEKS = 13;

    private const array GRID_ROWS = ['gross', 'scheduled_receipts', 'projected_on_hand', 'net', 'planned_receipt', 'planned_release'];

    public function __construct(private readonly MaterialPlanningService $planning) {}

    public function index(): Response
    {
        Gate::authorize('manufacturing.view');

        $companyId = Company::current()->id;
        $warehouses = Warehouse::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('code')->get(['id', 'code', 'name']);
        $run = MrpRun::query()->with(['warehouse', 'runner'])->where('company_id', $companyId)->latest('run_at')->latest('id')->first();

        return Inertia::render('manufacturing/planning/index', [
            'warehouses' => $warehouses->map(fn (Warehouse $warehouse): array => ['id' => $warehouse->id, 'label' => $warehouse->code.' · '.$warehouse->name])->values()->all(),
            'defaults' => [
                'horizon_weeks' => $run->horizon_weeks ?? 4,
                'demand_source' => $run->demand_source ?? 'forecast_and_orders',
                'warehouse_id' => $run->warehouse_id ?? $warehouses->first()?->id,
            ],
            'run' => $run === null ? null : [
                'id' => $run->id,
                'horizon_weeks' => $run->horizon_weeks,
                'demand_source' => $run->demand_source,
                'warehouse' => $run->warehouse !== null ? $run->warehouse->code.' · '.$run->warehouse->name : '—',
                'run_at' => $run->run_at->format('d M Y H:i'),
                'run_by' => $this->userName($run->runner),
                'stats' => [
                    'items' => (int) ($run->stats['items'] ?? 0),
                    'planned' => (int) ($run->stats['planned'] ?? 0),
                    'exceptions' => (int) ($run->stats['exceptions'] ?? 0),
                ],
            ],
            'weeks' => $run === null ? [] : $this->weeks(CarbonImmutable::parse($run->start_week), $run->horizon_weeks),
            'grids' => $run === null ? [] : $this->grids($run),
            'plannedOrders' => $run === null ? [] : $this->plannedOrders($run),
            'forecast' => $this->forecast($companyId),
            'lotSizings' => array_map(fn (LotSizing $sizing): array => ['value' => $sizing->value, 'label' => $sizing->label()], LotSizing::cases()),
            'can' => [
                'run' => Gate::allows('manufacturing.planning.run'),
                'firmBuy' => Gate::allows('manufacturing.planning.run') && Gate::allows('purchasing.requests.manage') && MaterialPlanningService::canFirmBuy(),
                'firmBuyNote' => match (true) {
                    ! MaterialPlanningService::canFirmBuy() => 'Firming Buy rows needs the Purchasing module (purchase requests), which is not installed yet.',
                    ! Gate::allows('purchasing.requests.manage') => 'Firming Buy rows needs the Manage purchase requests permission.',
                    default => null,
                },
            ],
        ]);
    }

    public function run(Request $request): RedirectResponse
    {
        Gate::authorize('manufacturing.planning.run');

        $data = $request->validate([
            'horizon_weeks' => ['required', 'integer', Rule::in(MrpRun::HORIZONS)],
            'demand_source' => ['required', 'string', Rule::in(MrpRun::DEMAND_SOURCES)],
            'warehouse_id' => ['required', 'integer'],
        ]);
        $warehouse = Warehouse::query()->where('company_id', Company::current()->id)->where('status', RecordStatus::Active)->whereKey((int) $data['warehouse_id'])->first();

        if ($warehouse === null) {
            return back()->withErrors(['warehouse_id' => 'Select an active warehouse.']);
        }

        $run = $this->planning->run($this->actor($request), (int) $data['horizon_weeks'], (string) $data['demand_source'], $warehouse);
        Inertia::flash('message', 'Planning run finished: '.($run->stats['planned'] ?? 0).' planned order(s), '.($run->stats['exceptions'] ?? 0).' exception(s).');

        return to_route('manufacturing.planning.index');
    }

    public function firm(Request $request): RedirectResponse
    {
        Gate::authorize('manufacturing.planning.run');

        $data = $request->validate([
            'type' => ['required', Rule::enum(PlannedOrderType::class)],
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);
        $ids = array_values(array_map('intval', $data['ids']));
        $user = $this->actor($request);

        if ($data['type'] === PlannedOrderType::Buy->value) {
            Gate::authorize('purchasing.requests.manage');

            if (! MaterialPlanningService::canFirmBuy()) {
                return back()->withErrors(['ids' => 'Purchase requests are not available yet (Purchasing module not installed).']);
            }

            $result = $this->planning->firmBuy($user, $ids);
            Inertia::flash('message', $result['lines'] === 0 ? 'Nothing to firm.' : $result['lines'].' planned order(s) firmed as purchase request lines.');

            return to_route('manufacturing.planning.index');
        }

        $result = $this->planning->firmMake($user, $ids);
        $message = $result['documents'] === [] ? 'No production orders created.' : count($result['documents']).' draft production order(s) created: '.implode(', ', $result['documents']).'.';

        if ($result['skipped'] !== []) {
            $message .= ' Skipped (no active BOM or stock location): '.implode(', ', $result['skipped']).'.';
        }

        Inertia::flash('message', $message);

        return to_route('manufacturing.planning.index');
    }

    public function updateForecast(Request $request): RedirectResponse
    {
        Gate::authorize('manufacturing.planning.run');

        $data = $request->validate([
            'item_id' => ['required', 'integer'],
            'weeks' => ['required', 'array', 'min:1', 'max:'.self::FORECAST_WEEKS],
            'weeks.*.week_start' => ['required', 'date_format:Y-m-d'],
            'weeks.*.qty' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);
        $item = Item::query()->where('company_id', Company::current()->id)->whereKey((int) $data['item_id'])->first();

        if ($item === null) {
            return back()->withErrors(['item_id' => 'Select an item.']);
        }

        $weeks = [];

        foreach ($data['weeks'] as $week) {
            $weeks[(string) $week['week_start']] = isset($week['qty']) ? (string) $week['qty'] : null;
        }

        $this->planning->saveForecast($this->actor($request), $item, $weeks);
        Inertia::flash('message', "Forecast for {$item->sku} saved.");

        return to_route('manufacturing.planning.index');
    }

    /** Planning parameters of one item (lead time, safety stock, lot sizing). */
    public function updateItem(Request $request, Item $item): RedirectResponse
    {
        Gate::authorize('manufacturing.planning.run');
        abort_unless($item->company_id === Company::current()->id, 404);

        $data = $request->validate([
            'lead_time_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'safety_stock' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'lot_sizing' => ['required', Rule::enum(LotSizing::class)],
            'lot_size' => ['nullable', 'numeric', 'gt:0', 'max:999999999', Rule::requiredIf($request->input('lot_sizing') === LotSizing::Fixed->value)],
            'moq' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
            'order_multiple' => ['nullable', 'numeric', 'min:0', 'max:999999999'],
        ]);

        $item->lead_time_days = (int) $data['lead_time_days'];
        $item->safety_stock = (string) $data['safety_stock'];
        $item->lot_sizing = LotSizing::from((string) $data['lot_sizing']);
        $item->lot_size = isset($data['lot_size']) ? (string) $data['lot_size'] : null;
        $item->moq = isset($data['moq']) ? (string) $data['moq'] : null;
        $item->order_multiple = isset($data['order_multiple']) ? (string) $data['order_multiple'] : null;
        $item->updated_by = $this->actor($request)->id;
        $changes = array_keys($item->getDirty());
        $item->save();

        ActivityLogger::record('item.planning_updated', $item, "Updated planning parameters of {$item->sku}.", ['fields' => $changes]);
        Inertia::flash('message', "Planning parameters of {$item->sku} saved. Run planning again to apply them.");

        return to_route('manufacturing.planning.index');
    }

    /** @return list<array{start: string, label: string}> */
    private function weeks(CarbonImmutable $start, int $count): array
    {
        $weeks = [];

        for ($week = 0; $week < $count; $week++) {
            $date = $start->addWeeks($week);
            $weeks[] = ['start' => $date->toDateString(), 'label' => PlanningEngine::weekLabel($date)];
        }

        return $weeks;
    }

    /** @return list<array<string, mixed>> */
    private function grids(MrpRun $run): array
    {
        $buckets = MrpBucket::query()->where('run_id', $run->id)->orderBy('week_start')->get()->groupBy('item_id');
        $items = Item::query()->with('baseUom')->whereIn('id', $buckets->keys())->get()->keyBy('id');
        $makes = Bom::query()->whereIn('item_id', $buckets->keys())->where('status', BomStatus::Active)->pluck('item_id')->flip();
        $grids = [];

        foreach ($buckets as $itemId => $rows) {
            $item = $items->get($itemId);

            if ($item === null) {
                continue;
            }

            $precision = $item->baseUom->rounding_precision ?? 4;
            $uom = $item->baseUom->symbol ?? '';
            /** @var MrpBucket $first */
            $first = $rows->first();
            // Available at the start = first projected − first receipts + first gross.
            $available = BigDecimal::of($first->projected_on_hand)->minus($first->scheduled_receipts)->minus($first->planned_receipt)->plus($first->gross);
            $lot = match ($item->lot_sizing) {
                LotSizing::Fixed => 'batch '.Format::qty($item->lot_size, $precision),
                LotSizing::MoqMultiple => 'MOQ '.Format::qty($item->moq ?? '0', $precision).($item->order_multiple !== null ? ' × '.Format::qty($item->order_multiple, $precision) : ''),
                LotSizing::LotForLot => 'lot for lot',
            };
            $grid = [
                'item_id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'uom' => $uom,
                'level' => (int) $first->level,
                'make' => $makes->has($item->id),
                'summary' => 'Available '.Format::qty($available, $precision).' '.$uom.' · safety '.Format::qty($item->safety_stock, $precision).' · '.$lot.' · lead time '.$item->lead_time_days.' d',
                'params' => [
                    'lead_time_days' => (string) $item->lead_time_days,
                    'safety_stock' => Format::raw($item->safety_stock) ?? '0',
                    'lot_sizing' => $item->lot_sizing->value,
                    'lot_size' => Format::raw($item->lot_size) ?? '',
                    'moq' => Format::raw($item->moq) ?? '',
                    'order_multiple' => Format::raw($item->order_multiple) ?? '',
                ],
                'rows' => [],
            ];

            foreach (self::GRID_ROWS as $key) {
                $grid['rows'][$key] = $rows->map(function (MrpBucket $bucket) use ($key, $precision): string {
                    $value = (string) $bucket->getAttribute($key);

                    return $key !== 'projected_on_hand' && BigDecimal::of($value)->isZero() ? '' : Format::qty($value, $precision);
                })->values()->all();
            }

            $grids[] = $grid;
        }

        usort($grids, fn (array $a, array $b): int => [$a['level'], $a['sku']] <=> [$b['level'], $b['sku']]);

        return $grids;
    }

    /** @return list<array<string, mixed>> */
    private function plannedOrders(MrpRun $run): array
    {
        $rows = MrpPlannedOrder::query()->with(['item.baseUom'])->where('run_id', $run->id)->orderBy('level')->orderBy('due_date')->orderBy('id')->get();
        $orders = ProductionOrder::query()
            ->whereIn('id', $rows->filter(fn (MrpPlannedOrder $row): bool => $row->supply_type === 'production_order' || $row->firmed_as_type === 'production_order')
                ->map(fn (MrpPlannedOrder $row): ?int => $row->supply_type === 'production_order' ? $row->supply_id : $row->firmed_as_id)
                ->filter()->values()->all())
            ->pluck('number', 'id');

        return array_values($rows->map(function (MrpPlannedOrder $row) use ($orders): array {
            $precision = $row->item->baseUom->rounding_precision ?? 4;
            $supply = match ($row->supply_type) {
                null => null,
                'production_order' => ['label' => $orders->get((int) $row->supply_id) ?? 'Production order', 'order_id' => $row->supply_id],
                'stock_document' => ['label' => 'Draft receipt #'.$row->supply_id, 'order_id' => null],
                default => ['label' => str_replace('_', ' ', ucfirst((string) $row->supply_type)).' #'.$row->supply_id, 'order_id' => null],
            };

            return [
                'id' => $row->id,
                'type' => $row->type->value,
                'type_label' => $row->type->label(),
                'item_id' => $row->item_id,
                'sku' => $row->item->sku ?? '',
                'item' => $row->item->name ?? '',
                'qty' => Format::qty($row->qty, $precision).' '.($row->item->baseUom->symbol ?? ''),
                'level' => $row->level,
                'release' => $row->release_date !== null ? PlanningEngine::weekLabel($row->release_date) : null,
                'release_date' => $row->release_date?->format('d M Y'),
                'due' => PlanningEngine::weekLabel($row->due_date),
                'due_date' => $row->due_date->format('d M Y'),
                'exception' => $row->exception?->value,
                'exception_label' => $row->exception_note ?? $row->exception?->label(),
                'supply' => $supply,
                'firmed' => $row->firmed_at === null ? null : [
                    'type' => $row->firmed_as_type,
                    'label' => $row->firmed_as_type === 'production_order'
                        ? ($orders->get((int) $row->firmed_as_id) ?? 'Production order')
                        : 'Purchase request'.($row->firmed_as_id !== null ? ' #'.$row->firmed_as_id : ''),
                    'order_id' => $row->firmed_as_type === 'production_order' ? $row->firmed_as_id : null,
                ],
                'firmable' => $row->isFirmable(),
            ];
        })->all());
    }

    /** @return array{weeks: list<array{start: string, label: string}>, items: list<array{id: int, label: string, qty: array<string, string>}>, options: list<array{value: string, label: string}>} */
    private function forecast(int $companyId): array
    {
        $start = CarbonImmutable::today()->startOfWeek(CarbonInterface::MONDAY);
        $weeks = $this->weeks($start, self::FORECAST_WEEKS);
        $rows = DemandForecast::query()
            ->with('item')
            ->where('company_id', $companyId)
            ->whereDate('week_start', '>=', $start->toDateString())
            ->whereDate('week_start', '<=', $start->addWeeks(self::FORECAST_WEEKS - 1)->toDateString())
            ->get()
            ->groupBy('item_id');
        $items = [];

        foreach ($rows as $itemId => $forecasts) {
            $item = $forecasts->first()?->item;
            $items[] = [
                'id' => (int) $itemId,
                'label' => $item !== null ? $item->label() : (string) $itemId,
                'qty' => $forecasts->mapWithKeys(fn (DemandForecast $forecast): array => [$forecast->week_start->toDateString() => Format::raw($forecast->qty) ?? '0'])->all(),
            ];
        }

        usort($items, fn (array $a, array $b): int => strcmp($a['label'], $b['label']));
        $withBom = Bom::query()->where('company_id', $companyId)->where('status', BomStatus::Active)->pluck('item_id')->all();
        $options = array_values(Item::query()
            ->where('company_id', $companyId)
            ->where('status', RecordStatus::Active)
            ->where(fn ($query) => $query->whereIn('id', $withBom)->orWhere('is_sellable', true)->orWhere('is_manufactured', true))
            ->orderBy('sku')
            ->limit(500)
            ->get()
            ->map(fn (Item $item): array => ['value' => (string) $item->id, 'label' => $item->label()])
            ->all());

        return ['weeks' => $weeks, 'items' => $items, 'options' => $options];
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
