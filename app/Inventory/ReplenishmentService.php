<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\ReplenishBy;
use App\Manufacturing\BomService;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\ProductionOrderService;
use App\Models\Company;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\ReorderRule;
use App\Models\User;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reorder suggestions per warehouse: projected = on hand + incoming − reserved; when projected < min,
 * suggested = max − projected rounded UP to the rule's multiple. Incoming counts open receipts, transfers
 * in transit and the unproduced quantity of open production orders (draft, released, in progress).
 */
class ReplenishmentService
{
    public function __construct(private readonly ProductionOrderService $orders) {}

    /**
     * @return list<array{rule: ReorderRule, on_hand: BigDecimal, incoming: BigDecimal, reserved: BigDecimal, projected: BigDecimal, suggested: BigDecimal}>
     */
    public function suggestions(?int $warehouseId = null): array
    {
        $companyId = Company::current()->id;
        $rules = ReorderRule::query()
            ->with(['item.baseUom', 'warehouse'])
            ->where('company_id', $companyId)
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->orderBy('id')
            ->get();

        if ($rules->isEmpty()) {
            return [];
        }

        $itemIds = $rules->pluck('item_id')->unique()->all();
        $stock = DB::table('stock_balances')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->where('locations.type', LocationType::Internal->value)
            ->whereIn('stock_balances.item_id', $itemIds)
            ->groupBy('stock_balances.item_id', 'locations.warehouse_id')
            ->selectRaw('stock_balances.item_id, locations.warehouse_id, SUM(stock_balances.qty_on_hand) as on_hand, SUM(stock_balances.qty_reserved) as reserved')
            ->get()
            ->keyBy(fn (object $row): string => $row->item_id.':'.$row->warehouse_id);

        $incoming = DB::table('stock_document_lines')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_document_lines.document_id')
            ->join('locations', 'locations.id', '=', 'stock_document_lines.to_location_id')
            ->where('stock_documents.company_id', $companyId)
            ->whereIn('stock_document_lines.item_id', $itemIds)
            ->where(fn ($query) => $query
                ->where(fn ($receipts) => $receipts
                    ->where('stock_documents.doc_type', DocumentType::Receipt->value)
                    ->whereIn('stock_documents.status', [DocumentStatus::Draft->value, DocumentStatus::ForApproval->value]))
                ->orWhere(fn ($transfers) => $transfers
                    ->where('stock_documents.doc_type', DocumentType::Transfer->value)
                    ->where('stock_documents.status', DocumentStatus::InTransit->value)))
            ->groupBy('stock_document_lines.item_id', 'locations.warehouse_id')
            ->selectRaw('stock_document_lines.item_id, locations.warehouse_id, SUM(stock_document_lines.qty_base) as qty')
            ->get()
            ->keyBy(fn (object $row): string => $row->item_id.':'.$row->warehouse_id);

        $producing = DB::table('production_orders')
            ->join('locations', 'locations.id', '=', 'production_orders.output_location_id')
            ->where('production_orders.company_id', $companyId)
            ->whereIn('production_orders.item_id', $itemIds)
            ->whereIn('production_orders.status', [ProductionOrderStatus::Draft->value, ProductionOrderStatus::Released->value, ProductionOrderStatus::InProgress->value])
            ->whereColumn('production_orders.planned_qty', '>', 'production_orders.produced_qty')
            ->groupBy('production_orders.item_id', 'locations.warehouse_id')
            ->selectRaw('production_orders.item_id, locations.warehouse_id, SUM(production_orders.planned_qty - production_orders.produced_qty) as qty')
            ->get()
            ->keyBy(fn (object $row): string => $row->item_id.':'.$row->warehouse_id);

        $rows = [];

        foreach ($rules as $rule) {
            $key = $rule->item_id.':'.$rule->warehouse_id;
            $onHand = BigDecimal::of((string) ($stock->get($key)->on_hand ?? '0'));
            $reserved = BigDecimal::of((string) ($stock->get($key)->reserved ?? '0'));
            $in = BigDecimal::of((string) ($incoming->get($key)->qty ?? '0'))->plus(BigDecimal::of((string) ($producing->get($key)->qty ?? '0')));
            $projected = $onHand->plus($in)->minus($reserved);
            $suggested = self::suggest($rule->min_qty, $rule->max_qty, $rule->multiple, $projected);

            if ($suggested === null) {
                continue;
            }

            $rows[] = [
                'rule' => $rule,
                'on_hand' => $onHand,
                'incoming' => $in,
                'reserved' => $reserved,
                'projected' => $projected,
                'suggested' => $suggested,
            ];
        }

        return $rows;
    }

    public function countBelowMin(): int
    {
        return count($this->suggestions());
    }

    /**
     * Draft production orders (manufacturing ProductionOrderService) for the selected Make suggestions:
     * the suggested quantity, made into the warehouse's main stock location. Items without an active BOM
     * or without a usable location are skipped and reported.
     *
     * @param  list<int>  $ruleIds
     * @return array{orders: list<ProductionOrder>, skipped: list<string>}
     */
    public function createProductionOrders(User $user, array $ruleIds): array
    {
        $orders = [];
        $skipped = [];

        foreach ($this->suggestions() as $row) {
            $rule = $row['rule'];

            if (! in_array($rule->id, $ruleIds, true) || ! self::isMake($rule)) {
                continue;
            }

            $location = self::mainLocation($rule->warehouse_id);

            if (BomService::activeFor($rule->item_id) === null || $location === null) {
                $skipped[] = $rule->item->sku ?? (string) $rule->item_id;

                continue;
            }

            $orders[] = $this->orders->create($user, [
                'item_id' => $rule->item_id,
                'planned_qty' => (string) $row['suggested'],
                'planned_date' => CarbonImmutable::today()->toDateString(),
                'source_location_id' => $location->id,
                'output_location_id' => $location->id,
                'notes' => 'Replenishment: projected '.Format::raw($row['projected']).' below minimum '.Format::raw($rule->min_qty).'.',
            ]);
        }

        return ['orders' => $orders, 'skipped' => $skipped];
    }

    /** The warehouse's main internal location: its …/STOCK location, else the first active top-level one. */
    public static function mainLocation(int $warehouseId): ?Location
    {
        $candidates = Location::query()
            ->where('warehouse_id', $warehouseId)
            ->where('type', LocationType::Internal)
            ->where('status', RecordStatus::Active)
            ->where('is_quarantine', false)
            ->orderByRaw('CASE WHEN parent_id IS NULL THEN 0 ELSE 1 END')
            ->orderBy('code')
            ->get();

        return $candidates->first(fn (Location $location): bool => str_ends_with($location->code, '/STOCK')) ?? $candidates->first();
    }

    /** Suggested quantity, or null when projected stock is not below the minimum. */
    public static function suggest(string $min, string $max, string $multiple, BigDecimal $projected): ?BigDecimal
    {
        if (! $projected->isLessThan($min)) {
            return null;
        }

        $need = BigDecimal::of($max)->minus($projected);

        if ($need->isNegativeOrZero()) {
            return null;
        }

        $step = BigDecimal::of($multiple);

        if ($step->isNegativeOrZero()) {
            return $need;
        }

        return $need->dividedBy($step, 0, RoundingMode::Ceiling)->multipliedBy($step);
    }

    public static function isMake(ReorderRule $rule): bool
    {
        return $rule->replenish_by === ReplenishBy::Production;
    }
}
