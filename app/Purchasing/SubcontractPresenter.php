<?php

namespace App\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\ReasonAffects;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\Enums\ProductionOrderType;
use App\Manufacturing\ProductionOrderService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Subcontracting props: the subcontract panel of the purchase order page and the "At subcontractors" page.
 */
class SubcontractPresenter
{
    /** Open subcontract orders per location whose components the "At subcontractors" page lists. */
    public const int ORDERS_PER_LOCATION = 50;

    public function __construct(
        private readonly SubcontractService $subcontracts,
        private readonly ProductionOrderService $orders,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    /**
     * Who may run each operation (permissions only; statuses are checked per order).
     *
     * @return array{send: bool, return: bool, write_off: bool, receive: bool}
     */
    public static function abilities(): array
    {
        $move = Gate::allows('inventory.documents.create') && Gate::allows('inventory.documents.post');
        $approval = InventorySetting::current()->enabled(Feature::AdjustmentApproval);

        return [
            'send' => $move,
            'return' => $move,
            'write_off' => $move && (! $approval || Gate::allows('inventory.adjustments.approve')),
            'receive' => $move,
        ];
    }

    /**
     * Subcontract panel of the purchase order page: null when subcontracting is off or the order has no subcontract line.
     *
     * @return array<string, mixed>|null
     */
    public function forOrder(PurchaseOrder $order): ?array
    {
        if (! PurchasingSetting::current()->enabled(PurchasingFeature::Subcontracting)) {
            return null;
        }

        $lines = PurchaseOrderLine::query()
            ->where('purchase_order_id', $order->id)
            ->where('line_type', LineType::Subcontract->value)
            ->with(['item.baseUom', 'uom'])
            ->orderBy('line_no')
            ->get();

        if ($lines->isEmpty()) {
            return null;
        }

        $can = self::abilities();
        $sendable = in_array($order->status, SubcontractService::SENDABLE, true);
        $returnable = in_array($order->status, SubcontractService::RETURNABLE, true);
        $receivable = $this->progress->isReceivable($order);
        $qualityHold = InventorySetting::current()->enabled(Feature::QualityHold);
        $rows = [];

        foreach ($lines as $line) {
            $production = $line->production_order_id === null ? null : ProductionOrder::query()->with(['materials.item.baseUom', 'consumeLocation', 'sourceLocation', 'outputLocation'])->find($line->production_order_id);
            $running = $production !== null && $production->status->isRunning();
            $item = $line->item;
            $components = $production === null || $item === null ? [] : $this->components($production, $this->subcontracts->factor($item, $line));
            $atSubcontractor = array_filter($components, fn (array $component): bool => BigDecimal::of($component['at_subcontractor_raw'])->isPositive());

            $rows[] = [
                'id' => $line->id,
                'line_no' => $line->line_no,
                'item_label' => $item === null ? $line->description : $item->sku.' '.$item->name,
                'unit' => $line->unitLabel(),
                'ordered' => Format::raw($line->qty_ordered),
                'received' => Format::raw($line->qty_received),
                'scrap' => Format::raw($line->scrap_qty),
                'open' => Format::raw(BigDecimal::max(BigDecimal::of($line->qty_ordered)->minus($line->qty_received), BigDecimal::zero())),
                'lot_tracked' => $item?->isLotTracked() ?? false,
                'has_expiry' => $item !== null && $item->isLotTracked() && $item->has_expiry,
                'qc_hold' => $qualityHold && ($item->qc_required ?? false),
                'production_order' => $production === null ? null : [
                    'id' => $production->id,
                    'number' => $production->number,
                    'status' => $production->status->value,
                    'status_label' => $production->status->label(),
                    'source' => $production->sourceLocation->code ?? null,
                    'consume' => $production->consumeLocation->code ?? null,
                    'output_location_id' => $production->output_location_id,
                ],
                'components' => $components,
                'documents' => $production === null ? [] : $this->documents($production),
                'can' => [
                    'send' => $can['send'] && $sendable && $running,
                    'return' => $can['return'] && $returnable && $running && $atSubcontractor !== [],
                    'write_off' => $can['write_off'] && $returnable && $running && $atSubcontractor !== [],
                    'receive' => $can['receive'] && $receivable && $running,
                ],
            ];
        }

        return [
            'lines' => $rows,
            'locations' => Location::query()
                ->where('company_id', $order->company_id)
                ->where('type', LocationType::Internal)
                ->where('status', RecordStatus::Active)
                ->orderBy('code')
                ->get()
                ->map(fn (Location $location): array => ['id' => $location->id, 'label' => $location->code.' · '.$location->name])
                ->values()->all(),
            'reasonCodes' => ReasonCode::query()
                ->where('company_id', $order->company_id)
                ->where('status', RecordStatus::Active)
                ->whereIn('affects', array_map(fn (ReasonAffects $affects): string => $affects->value, SubcontractService::WRITE_OFF_REASONS))
                ->orderBy('code')
                ->get()
                ->map(fn (ReasonCode $reason): array => ['id' => $reason->id, 'label' => $reason->code.' · '.$reason->name])
                ->values()->all(),
            'today' => now()->toDateString(),
            // A fresh key per page load; the panel puts it into a dialog each time the dialog opens.
            'idempotencyKey' => (string) Str::uuid(),
            'can' => ['view_production_orders' => self::canViewProductionOrders()],
        ];
    }

    /**
     * "At subcontractors" page: stock per subcontractor location and the subcontract lines with components there.
     *
     * @return array<string, mixed>
     */
    public function stock(?int $locationId): array
    {
        $companyId = Company::current()->id;
        $values = Gate::allows('inventory.costs.view');
        $locations = Location::query()
            ->where('company_id', $companyId)
            ->where('type', LocationType::Subcontractor)
            ->orderBy('code')
            ->get();
        $selected = $locations->firstWhere('id', $locationId);
        $scope = $selected === null ? $locations : $locations->where('id', $selected->id);
        $suppliers = Supplier::query()->whereIn('id', $locations->pluck('supplier_id')->filter()->all())->pluck('name', 'id');

        $balances = StockBalance::query()
            ->whereIn('location_id', $scope->pluck('id')->all())
            ->where('qty_on_hand', '!=', 0)
            ->with(['item.baseUom', 'lot', 'location'])
            ->orderBy('location_id')
            ->orderBy('item_id')
            ->get();
        $total = BigDecimal::zero();
        $stock = [];

        foreach ($balances as $balance) {
            $total = $total->plus($balance->value);
            $precision = $balance->item->baseUom->rounding_precision ?? 4;
            $stock[] = [
                'location' => $balance->location->code ?? '',
                'item' => $balance->item === null ? '' : $balance->item->sku.' '.$balance->item->name,
                'lot' => $balance->lot->lot_no ?? null,
                'qty' => Format::qty($balance->qty_on_hand, $precision).' '.($balance->item->baseUom->symbol ?? ''),
                'value' => $values ? Format::money($balance->value) : null,
            ];
        }

        $orders = [];
        $openStatuses = array_map(fn (ProductionOrderStatus $status): string => $status->value, ProductionOrderStatus::open());
        $openQuery = fn () => ProductionOrder::query()
            ->where('company_id', $companyId)
            ->where('order_type', ProductionOrderType::Subcontract->value)
            ->whereIn('consume_location_id', $scope->pluck('id')->all())
            ->whereIn('status', $openStatuses);
        // Open subcontract lines are counted over every open order; the components there are read for the oldest
        // ORDERS_PER_LOCATION open orders of each location (one ledger read per order), the rest is a "more" note.
        $openLines = PurchaseOrderLine::query()
            ->whereIn('id', $openQuery()->whereNotNull('purchase_order_line_id')->select('purchase_order_line_id'))
            ->whereHas('order', fn ($query) => $query->whereNotIn('status', [PurchaseOrderStatus::Closed->value, PurchaseOrderStatus::Cancelled->value]))
            ->count();
        $productionOrders = collect();
        $more = [];

        foreach ($scope as $location) {
            $atLocation = $openQuery()->where('consume_location_id', $location->id)->orderBy('id')->limit(self::ORDERS_PER_LOCATION + 1)->get();

            if ($atLocation->count() > self::ORDERS_PER_LOCATION) {
                $more[] = [
                    'location' => $location->code,
                    'count' => $openQuery()->where('consume_location_id', $location->id)->count() - self::ORDERS_PER_LOCATION,
                ];
                $atLocation = $atLocation->take(self::ORDERS_PER_LOCATION);
            }

            foreach ($atLocation as $production) {
                $production->setRelation('consumeLocation', $location);
                $productionOrders->push($production);
            }
        }

        $poLines = PurchaseOrderLine::query()->whereIn('id', $productionOrders->pluck('purchase_order_line_id')->filter()->all())->with('order')->get()->keyBy('id');
        $components = [];

        foreach ($productionOrders as $production) {
            $components[$production->id] = $this->orders->componentsAtSubcontractor($production);
        }

        $items = Item::query()->with('baseUom')->whereIn('id', array_unique(array_merge([], ...array_map(array_keys(...), array_values($components)))))->get()->keyBy('id');

        foreach ($productionOrders as $production) {
            $at = $components[$production->id];
            $poLine = $poLines->get((int) $production->purchase_order_line_id);
            $closed = $poLine?->order !== null && in_array($poLine->order->status, [PurchaseOrderStatus::Closed, PurchaseOrderStatus::Cancelled], true);

            foreach ($at as $itemId => $qty) {
                $item = $items->get($itemId);
                $orders[] = [
                    'location' => $production->consumeLocation->code ?? '',
                    'purchase_order_id' => $poLine?->purchase_order_id,
                    'purchase_order' => $poLine?->order?->number,
                    'line_no' => $poLine?->line_no,
                    'production_order_id' => $production->id,
                    'production_order' => $production->number,
                    'item' => $item === null ? "#{$itemId}" : $item->sku.' '.$item->name,
                    'qty' => Format::qty($qty, $item->baseUom->rounding_precision ?? 4).' '.($item->baseUom->symbol ?? ''),
                    'status' => $closed || $production->status === ProductionOrderStatus::Completed ? 'return' : 'open',
                ];
            }
        }

        return [
            'filters' => ['location' => $selected?->id],
            'locations' => $locations->map(fn (Location $location): array => [
                'id' => $location->id,
                'label' => $location->code.' · '.($suppliers[$location->supplier_id] ?? $location->name),
            ])->values()->all(),
            'summary' => [
                'value' => $values ? Format::money($total) : null,
                'locations' => $scope->count(),
                'open_lines' => $openLines,
                'to_return' => count(array_filter($orders, fn (array $row): bool => $row['status'] === 'return')),
            ],
            'stock' => $stock,
            'orders' => $orders,
            'more' => $more,
            'can' => ['view_values' => $values, 'view_production_orders' => self::canViewProductionOrders()],
        ];
    }

    /** Production order numbers link to Manufacturing only for people who may open them there. */
    public static function canViewProductionOrders(): bool
    {
        return Gate::allows('manufacturing.view');
    }

    /**
     * Components of a subcontract order: required, sent, used, returned, written off and at the subcontractor
     * (base units), with the BOM qty per purchase order line unit for the receipt's materials table.
     *
     * @return list<array<string, mixed>>
     */
    private function components(ProductionOrder $production, BigDecimal $factor): array
    {
        $consume = (int) $production->consume_location_id;
        $moves = DB::table('stock_moves')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_moves.document_id')
            ->where('stock_documents.source_type', $production->getMorphClass())
            ->where('stock_documents.source_id', $production->id)
            ->where(fn ($query) => $query->where('stock_moves.to_location_id', $consume)->orWhere('stock_moves.from_location_id', $consume))
            ->get(['stock_moves.item_id', 'stock_moves.qty_base', 'stock_moves.to_location_id', 'stock_documents.doc_type']);
        $totals = [];

        foreach ($moves as $move) {
            $itemId = (int) $move->item_id;
            $in = (int) $move->to_location_id === $consume;
            $bucket = $in ? 'sent' : match ((string) $move->doc_type) {
                DocumentType::Scrap->value => 'written_off',
                DocumentType::ProductionIssue->value => 'used',
                default => 'returned',
            };
            $totals[$itemId][$bucket] = ($totals[$itemId][$bucket] ?? BigDecimal::zero())->plus((string) $move->qty_base);
        }

        $at = $this->orders->componentsAtSubcontractor($production);
        $rows = [];

        foreach ($production->materials->sortBy('line_no') as $material) {
            $item = $material->item;

            if ($item === null) {
                continue;
            }

            $precision = $item->baseUom->rounding_precision ?? 4;
            $sum = fn (string $bucket): BigDecimal => $totals[$item->id][$bucket] ?? BigDecimal::zero();
            $atQty = BigDecimal::of($at[$item->id] ?? '0');
            $toSend = BigDecimal::max(BigDecimal::of($material->required_qty)->minus($material->issued_qty)->minus($atQty), BigDecimal::zero());

            $rows[] = [
                'item_id' => $item->id,
                'label' => $item->sku.' '.$item->name,
                'unit' => $item->baseUom->symbol ?? '',
                'uom_id' => $item->base_uom_id,
                'precision' => $precision,
                'lot_tracked' => $item->isLotTracked(),
                'serial_tracked' => $item->isSerialTracked(),
                'per_order_unit' => Format::raw(BigDecimal::of($material->qty_per_unit)->multipliedBy($factor)->toScale(8, RoundingMode::HalfUp)),
                'required' => Format::qty($material->required_qty, $precision),
                'sent' => Format::qty($sum('sent'), $precision),
                'used' => Format::qty($sum('used'), $precision),
                'returned' => Format::qty($sum('returned'), $precision),
                'written_off' => Format::qty($sum('written_off'), $precision),
                'at_subcontractor' => Format::qty($atQty, $precision),
                'at_subcontractor_raw' => Format::raw($atQty) ?? '0',
                'to_send_raw' => Format::raw($toSend) ?? '0',
            ];
        }

        return $rows;
    }

    /** @return list<array{id: int, number: string, type: string, date: string}> */
    private function documents(ProductionOrder $production): array
    {
        $rows = [];

        foreach (StockDocument::query()->where('source_type', $production->getMorphClass())->where('source_id', $production->id)->where('status', DocumentStatus::Posted->value)->orderBy('id')->get() as $document) {
            $rows[] = [
                'id' => $document->id,
                'number' => $document->number,
                'type' => $document->doc_type->label(),
                'date' => $document->posting_date->toDateString(),
            ];
        }

        return $rows;
    }
}
