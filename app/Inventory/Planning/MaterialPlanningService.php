<?php

namespace App\Inventory\Planning;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Format;
use App\Inventory\ReplenishmentService;
use App\Manufacturing\BomService;
use App\Manufacturing\BomStructure;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\ManufacturingException;
use App\Manufacturing\ProductionOrderService;
use App\Models\Bom;
use App\Models\Company;
use App\Models\DemandForecast;
use App\Models\Item;
use App\Models\MrpBucket;
use App\Models\MrpPlannedOrder;
use App\Models\MrpRun;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Material planning (MRP-lite): gathers demand and supply for one warehouse, runs the pure PlanningEngine,
 * replaces the previous run's UNFIRMED planned orders and stores the bucket grid. Firming turns Make rows into
 * draft production orders and Buy rows into purchase request lines (Purchasing module). Never posts or reserves.
 *
 * Demand: forecast (forecast_and_orders only) + tagged DemandSource implementations + component demand of open
 * production orders (released: required − consumed − still reserved; draft: active BOM × open qty).
 * Supply: available on hand (internal, not quarantined, released lots, minus reservations), open production orders
 * (planned − produced), tagged SupplySource implementations; draft receipts count only while none is registered.
 *
 * Subcontract orders supply their finished item like in-house orders (planned − produced into the output location's
 * warehouse). Their component demand counts at the source until sent (required − consumed by receipts − reserved −
 * at the subcontractor); components already at the subcontractor are neither supply nor demand, and stock at
 * subcontractor locations never counts as on hand (internal locations only).
 */
class MaterialPlanningService
{
    /** Built by the Purchasing module; Buy firming is disabled until the class exists. */
    public const string PURCHASE_REQUESTS = 'App\\Purchasing\\PurchaseRequestService';

    public function __construct(
        private readonly PlanningEngine $engine,
        private readonly BomStructure $structure,
        private readonly ProductionOrderService $orders,
    ) {}

    /** The Purchasing module is installed (or a stand-in is bound in the container, e.g. in tests). */
    public static function canFirmBuy(): bool
    {
        return class_exists(self::PURCHASE_REQUESTS) || app()->bound(self::PURCHASE_REQUESTS);
    }

    public function run(User $user, int $horizon, string $demandSource, Warehouse $warehouse, ?CarbonImmutable $today = null): MrpRun
    {
        if (! in_array($horizon, MrpRun::HORIZONS, true)) {
            throw new ManufacturingException('Choose a horizon of 4, 8 or 13 weeks.', 'horizon_weeks');
        }

        if (! in_array($demandSource, MrpRun::DEMAND_SOURCES, true)) {
            throw new ManufacturingException('Choose a demand source.', 'demand_source');
        }

        $today = ($today ?? CarbonImmutable::today())->startOfDay();
        $company = Company::current();
        $items = $this->inputs($company->id, $warehouse->id, $demandSource, $today, $horizon);
        $plan = $this->engine->plan($today, $horizon, array_values(array_map(fn (array $row): PlanningItem => $row['input'], $items)));

        return DB::transaction(function () use ($user, $horizon, $demandSource, $warehouse, $today, $company, $items, $plan): MrpRun {
            MrpPlannedOrder::query()->where('company_id', $company->id)->whereNull('firmed_at')->delete();
            MrpBucket::query()->whereIn('run_id', MrpRun::query()->where('company_id', $company->id)->select('id'))->delete();

            $run = new MrpRun([
                'horizon_weeks' => $horizon,
                'demand_source' => $demandSource,
                'warehouse_id' => $warehouse->id,
                'start_week' => $today->startOfWeek(CarbonInterface::MONDAY)->toDateString(),
                'status' => 'completed',
                'run_at' => now(),
            ]);
            $run->company_id = $company->id;
            $run->run_by = $user->id;
            $run->save();

            $bucketRows = [];
            $planned = 0;

            foreach ($plan['buckets'] as $itemId => $buckets) {
                $active = array_filter($buckets, fn (array $bucket): bool => BigDecimal::of($bucket['gross'])->isPositive()
                    || BigDecimal::of($bucket['scheduled_receipts'])->isPositive()
                    || BigDecimal::of($bucket['planned_receipt'])->isPositive());

                if ($active === []) {
                    continue;
                }

                $planned++;

                foreach ($buckets as $bucket) {
                    $bucketRows[] = ['run_id' => $run->id, 'item_id' => $itemId, 'level' => $plan['levels'][$itemId] ?? 0, ...$bucket];
                }
            }

            foreach (array_chunk($bucketRows, 200) as $chunk) {
                MrpBucket::query()->insert(array_map(fn (array $row): array => [...$row, 'week_start' => $row['week_start']->toDateString()], $chunk));
            }

            $now = now();
            $orderRows = [];

            foreach ($plan['orders'] as $order) {
                $orderRows[] = [
                    'company_id' => $company->id,
                    'run_id' => $run->id,
                    'item_id' => $order['item_id'],
                    'type' => $order['type']->value,
                    'qty' => $order['qty'],
                    'uom_id' => $items[$order['item_id']]['item']->base_uom_id,
                    'release_date' => $order['release_date']->toDateString(),
                    'due_date' => $order['due_date']->toDateString(),
                    'exception' => $order['exception']?->value,
                    'exception_note' => $order['exception_note'],
                    'level' => $order['level'],
                    'supply_type' => null,
                    'supply_id' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach ($plan['supply'] as $message) {
                $orderRows[] = [
                    'company_id' => $company->id,
                    'run_id' => $run->id,
                    'item_id' => $message['item_id'],
                    'type' => $message['type']->value,
                    'qty' => $message['qty'],
                    'uom_id' => $items[$message['item_id']]['item']->base_uom_id,
                    'release_date' => null,
                    'due_date' => $message['due_date']->toDateString(),
                    'exception' => $message['exception']->value,
                    'exception_note' => $message['exception_note'],
                    'level' => $message['level'],
                    'supply_type' => $message['source_type'],
                    'supply_id' => $message['source_id'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            foreach (array_chunk($orderRows, 200) as $chunk) {
                MrpPlannedOrder::query()->insert($chunk);
            }

            $make = count(array_filter($plan['orders'], fn (array $order): bool => $order['type'] === PlannedOrderType::Make));
            $exceptions = count(array_filter($plan['orders'], fn (array $order): bool => $order['exception'] !== null)) + count($plan['supply']);
            $run->stats = [
                'items' => $planned,
                'planned' => count($plan['orders']),
                'make' => $make,
                'buy' => count($plan['orders']) - $make,
                'exceptions' => $exceptions,
            ];
            $run->save();

            ActivityLogger::record('mrp.run', $run, "Ran material planning for {$warehouse->code} ({$horizon} weeks): ".count($plan['orders'])." planned orders, {$exceptions} exceptions.", [
                'horizon_weeks' => $horizon,
                'demand_source' => $demandSource,
                'warehouse_id' => $warehouse->id,
            ]);

            return $run;
        }, attempts: 3);
    }

    /**
     * Make rows → draft production orders made into (and drawing from) the run warehouse's main stock location,
     * planned for the due date.
     *
     * @param  list<int>  $ids
     * @return array{documents: list<string>, skipped: list<string>}
     */
    public function firmMake(User $user, array $ids): array
    {
        return DB::transaction(function () use ($user, $ids): array {
            $documents = [];
            $skipped = [];

            foreach ($this->firmable($ids, PlannedOrderType::Make) as $planned) {
                $location = ReplenishmentService::mainLocation((int) $planned->run?->warehouse_id);
                $sku = $planned->item->sku ?? (string) $planned->item_id;

                if ($location === null || BomService::activeFor($planned->item_id) === null) {
                    $skipped[] = $sku;

                    continue;
                }

                $order = $this->orders->create($user, [
                    'item_id' => $planned->item_id,
                    'planned_qty' => (string) $planned->qty,
                    'planned_date' => $planned->due_date->toDateString(),
                    'source_location_id' => $location->id,
                    'output_location_id' => $location->id,
                    'notes' => 'Material planning: release '.PlanningEngine::weekLabel($planned->release_date ?? $planned->due_date).', due '.PlanningEngine::weekLabel($planned->due_date).'.',
                ]);
                $this->markFirmed($planned, $user, 'production_order', $order->id);
                $documents[] = $order->number;
            }

            if ($documents !== []) {
                ActivityLogger::record('mrp.firmed', null, 'Firmed '.count($documents).' planned order(s) as draft production orders: '.implode(', ', $documents).'.');
            }

            return ['documents' => $documents, 'skipped' => $skipped];
        }, attempts: 3);
    }

    /**
     * Buy rows → PurchaseRequestService::createFromSuggestions($lines, 'planning') (Purchasing module).
     *
     * @param  list<int>  $ids
     * @return array{lines: int, request_id: int|null}
     */
    public function firmBuy(User $user, array $ids): array
    {
        if (! self::canFirmBuy()) {
            throw new ManufacturingException('Purchase requests are not available yet (Purchasing module not installed).', 'ids');
        }

        return DB::transaction(function () use ($user, $ids): array {
            $rows = $this->firmable($ids, PlannedOrderType::Buy);

            if ($rows->isEmpty()) {
                return ['lines' => 0, 'request_id' => null];
            }

            $lines = $rows->map(fn (MrpPlannedOrder $planned): array => [
                'item_id' => $planned->item_id,
                'warehouse_id' => $planned->run?->warehouse_id,
                'qty' => Format::raw($planned->qty),
                'uom_id' => $planned->uom_id,
                'needed_by' => $planned->due_date->toDateString(),
                'est_unit_cost' => self::estimatedCost($planned->item),
                'source_type' => 'mrp_planned_order',
                'source_id' => $planned->id,
            ])->values()->all();

            $result = app(self::PURCHASE_REQUESTS)->createFromSuggestions($lines, 'planning');
            $requestId = self::modelId($result);

            foreach ($rows as $planned) {
                $this->markFirmed($planned, $user, 'purchase_request', $requestId);
            }

            ActivityLogger::record('mrp.firmed', null, 'Firmed '.count($lines).' planned order(s) as purchase request lines.', ['purchase_request_id' => $requestId]);

            return ['lines' => count($lines), 'request_id' => $requestId];
        }, attempts: 3);
    }

    /**
     * Replace one item's weekly forecast (zero or empty removes the week).
     *
     * @param  array<string, string|null>  $weeks  week start (Y-m-d, any day of the week) => qty
     */
    public function saveForecast(User $user, Item $item, array $weeks): int
    {
        return DB::transaction(function () use ($user, $item, $weeks): int {
            $saved = 0;

            foreach ($weeks as $date => $qty) {
                $week = CarbonImmutable::parse((string) $date)->startOfWeek(CarbonInterface::MONDAY)->toDateString();
                $value = BigDecimal::of($qty === null || trim($qty) === '' ? '0' : $qty);

                if ($value->isNegative()) {
                    throw new ManufacturingException('Forecast quantities cannot be negative.', "weeks.{$date}");
                }

                if ($value->isZero()) {
                    DemandForecast::query()->where('item_id', $item->id)->whereDate('week_start', $week)->delete();

                    continue;
                }

                $forecast = DemandForecast::query()->where('item_id', $item->id)->whereDate('week_start', $week)->first() ?? new DemandForecast(['item_id' => $item->id, 'week_start' => $week]);
                $forecast->company_id = $item->company_id;
                $forecast->qty = (string) $value->toScale(4, RoundingMode::HalfUp);
                $forecast->updated_by = $user->id;
                $forecast->save();
                $saved++;
            }

            ActivityLogger::record('mrp.forecast_updated', $item, "Updated the demand forecast of {$item->sku}.");

            return $saved;
        }, attempts: 3);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, MrpPlannedOrder>
     */
    private function firmable(array $ids, PlannedOrderType $type): Collection
    {
        return MrpPlannedOrder::query()
            ->with(['item', 'run'])
            ->where('company_id', Company::current()->id)
            ->whereIn('id', $ids)
            ->where('type', $type)
            ->whereNull('firmed_at')
            ->whereNull('supply_type')
            ->orderBy('due_date')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    private function markFirmed(MrpPlannedOrder $planned, User $user, string $type, ?int $id): void
    {
        $planned->firmed_as_type = $type;
        $planned->firmed_as_id = $id;
        $planned->firmed_by = $user->id;
        $planned->firmed_at = now();
        $planned->save();
    }

    private static function estimatedCost(?Item $item): ?string
    {
        if ($item === null) {
            return null;
        }

        return Format::raw($item->standard_cost !== null && $item->costing_method->value === 'standard' ? $item->standard_cost : $item->average_cost);
    }

    private static function modelId(mixed $result): ?int
    {
        if ($result instanceof Model) {
            return (int) $result->getKey();
        }

        if (is_iterable($result)) {
            foreach ($result as $first) {
                return self::modelId($first);
            }

            return null;
        }

        if (is_object($result) && isset($result->id) && is_numeric($result->id)) {
            return (int) $result->id;
        }

        return is_int($result) ? $result : null;
    }

    /**
     * Engine input per planned item, plus the item model.
     *
     * @return array<int, array{item: Item, input: PlanningItem}>
     */
    private function inputs(int $companyId, int $warehouseId, string $demandSource, CarbonImmutable $today, int $horizon): array
    {
        $start = $today->startOfWeek(CarbonInterface::MONDAY);
        $end = $start->addWeeks($horizon)->subDay();
        $past = $start->subYears(5);

        /** @var array<int, array<int, string>> $components */
        $components = [];
        $boms = Bom::query()->with('lines')->where('company_id', $companyId)->where('status', BomStatus::Active)->get();

        foreach ($boms as $bom) {
            foreach ($this->structure->requirements($bom) as $requirement) {
                $components[$bom->item_id][$requirement['item_id']] = (string) $requirement['qty_per_unit'];
            }
        }

        /** @var array<int, list<array{date: CarbonImmutable, qty: string}>> $demand */
        $demand = [];

        if ($demandSource === 'forecast_and_orders') {
            DemandForecast::query()->where('company_id', $companyId)->whereDate('week_start', '>=', $start->toDateString())->whereDate('week_start', '<=', $end->toDateString())
                ->get()
                ->each(function (DemandForecast $forecast) use (&$demand): void {
                    $demand[$forecast->item_id][] = ['date' => CarbonImmutable::parse($forecast->week_start), 'qty' => (string) $forecast->qty];
                });
        }

        $receipts = [];
        $orders = ProductionOrder::query()
            ->with(['item', 'materials', 'sourceLocation', 'outputLocation'])
            ->where('company_id', $companyId)
            ->whereIn('status', ProductionOrderStatus::open())
            ->get();

        foreach ($orders as $order) {
            $open = BigDecimal::of($order->planned_qty)->minus($order->produced_qty);
            $date = CarbonImmutable::parse($order->planned_date);

            if ($order->status !== ProductionOrderStatus::Completed && $open->isPositive() && $order->outputLocation?->warehouse_id === $warehouseId) {
                $receipts[$order->item_id][] = ['date' => $date, 'qty' => (string) $open, 'source_type' => 'production_order', 'source_id' => $order->id];
            }

            if ($order->sourceLocation?->warehouse_id !== $warehouseId) {
                continue;
            }

            $needed = $date->subWeeks(intdiv(max(0, $order->item->lead_time_days ?? 0) + 6, 7));

            if ($order->status === ProductionOrderStatus::Draft) {
                foreach ($components[$order->item_id] ?? [] as $componentId => $perUnit) {
                    $qty = $open->multipliedBy($perUnit)->toScale(4, RoundingMode::Up);

                    if ($qty->isPositive()) {
                        $demand[$componentId][] = ['date' => $needed, 'qty' => (string) $qty];
                    }
                }

                continue;
            }

            $atSubcontractor = $order->isSubcontract() ? $this->orders->componentsAtSubcontractor($order) : [];

            /** @var ProductionOrderMaterial $material */
            foreach ($order->materials as $material) {
                $remaining = BigDecimal::of($material->required_qty)
                    ->minus($material->issued_qty)
                    ->minus($material->backflushed_qty)
                    ->plus($material->returned_qty)
                    ->minus($material->reserved_qty)
                    ->minus($atSubcontractor[$material->item_id] ?? '0');

                if ($remaining->isPositive()) {
                    $demand[$material->item_id][] = ['date' => $needed, 'qty' => (string) $remaining->toScale(4)];
                }
            }
        }

        $candidateIds = array_keys($components);

        foreach ($components as $children) {
            array_push($candidateIds, ...array_keys($children));
        }

        array_push($candidateIds, ...array_keys($demand), ...array_keys($receipts));
        $candidateIds = array_values(array_unique(array_map('intval', $candidateIds)));

        foreach ($this->tagged(DemandSource::TAG) as $source) {
            if (! $source instanceof DemandSource) {
                continue;
            }

            foreach ($candidateIds as $itemId) {
                foreach ($source->openDemand($itemId, $past, $end) as $row) {
                    $demand[$itemId][] = ['date' => $row['date'], 'qty' => $row['qty_base']];
                }
            }
        }

        $supplySources = array_filter($this->tagged(SupplySource::TAG), fn (object $source): bool => $source instanceof SupplySource);

        foreach ($supplySources as $source) {
            foreach ($candidateIds as $itemId) {
                foreach ($source->openSupply($itemId, $past, $end) as $row) {
                    $receipts[$itemId][] = ['date' => $row['date'], 'qty' => $row['qty_base'], 'source_type' => $row['source_type'], 'source_id' => $row['source_id']];
                }
            }
        }

        if ($supplySources === []) {
            foreach ($this->draftReceipts($companyId, $warehouseId, $candidateIds) as $itemId => $rows) {
                $receipts[$itemId] = [...($receipts[$itemId] ?? []), ...$rows];
            }
        }

        $available = DB::table('stock_balances')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->leftJoin('lots', 'lots.id', '=', 'stock_balances.lot_id')
            ->where('locations.warehouse_id', $warehouseId)
            ->where('locations.type', LocationType::Internal->value)
            ->where('locations.is_quarantine', false)
            ->where(fn ($query) => $query->whereNull('stock_balances.lot_id')->orWhere('lots.qc_status', LotStatus::Released->value))
            ->whereIn('stock_balances.item_id', $candidateIds)
            ->groupBy('stock_balances.item_id')
            ->selectRaw('stock_balances.item_id, SUM(stock_balances.qty_on_hand - stock_balances.qty_reserved) as qty')
            ->pluck('qty', 'item_id');

        $result = [];

        foreach (Item::query()->with('baseUom')->where('company_id', $companyId)->whereIn('id', $candidateIds)->orderBy('id')->get() as $item) {
            $result[$item->id] = [
                'item' => $item,
                'input' => new PlanningItem(
                    id: $item->id,
                    make: isset($components[$item->id]),
                    available: (string) BigDecimal::of((string) ($available[$item->id] ?? '0'))->toScale(4, RoundingMode::HalfUp),
                    safetyStock: (string) $item->safety_stock,
                    leadTimeDays: $item->lead_time_days,
                    lotSizing: $item->lot_sizing,
                    lotSize: $item->lot_size,
                    moq: $item->moq,
                    multiple: $item->order_multiple,
                    precision: $item->baseUom->rounding_precision ?? 4,
                    components: $components[$item->id] ?? [],
                    demand: $demand[$item->id] ?? [],
                    receipts: $receipts[$item->id] ?? [],
                ),
            ];
        }

        return $result;
    }

    /**
     * Draft / for-approval receipts into the warehouse (fallback supply until Purchasing registers a SupplySource).
     *
     * @param  list<int>  $itemIds
     * @return array<int, list<array{date: CarbonImmutable, qty: string, source_type: string, source_id: int}>>
     */
    private function draftReceipts(int $companyId, int $warehouseId, array $itemIds): array
    {
        $rows = [];

        DB::table('stock_document_lines')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_document_lines.document_id')
            ->join('locations', 'locations.id', '=', 'stock_document_lines.to_location_id')
            ->where('stock_documents.company_id', $companyId)
            ->where('stock_documents.doc_type', DocumentType::Receipt->value)
            ->whereIn('stock_documents.status', [DocumentStatus::Draft->value, DocumentStatus::ForApproval->value])
            ->where('locations.warehouse_id', $warehouseId)
            ->whereIn('stock_document_lines.item_id', $itemIds)
            ->orderBy('stock_document_lines.id')
            ->get(['stock_document_lines.item_id', 'stock_document_lines.qty_base', 'stock_documents.id', 'stock_documents.posting_date'])
            ->each(function (object $line) use (&$rows): void {
                $rows[(int) $line->item_id][] = [
                    'date' => CarbonImmutable::parse((string) $line->posting_date),
                    'qty' => (string) $line->qty_base,
                    'source_type' => 'stock_document',
                    'source_id' => (int) $line->id,
                ];
            });

        return $rows;
    }

    /** @return list<object> */
    private function tagged(string $tag): array
    {
        $sources = [];

        foreach (app()->tagged($tag) as $source) {
            if (is_object($source)) {
                $sources[] = $source;
            }
        }

        return $sources;
    }
}
