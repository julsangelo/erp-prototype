<?php

namespace App\Http\Controllers\Manufacturing;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\Enums\Consumption;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\ManufacturingException;
use App\Manufacturing\ProductionOrderService;
use App\Models\Bom;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\User;
use App\Models\WorkCenter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class ProductionOrderController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly ProductionOrderService $orders) {}

    public function index(Request $request): Response
    {
        Gate::authorize('manufacturing.view');

        $search = $this->queryString($request, 'search');
        $workCenter = $this->queryInt($request, 'work_center');
        $due = $this->queryString($request, 'due');
        $today = CarbonImmutable::today();
        $orders = ProductionOrder::query()
            ->with(['item.baseUom', 'materials.item.baseUom', 'outputs.lot'])
            ->where('company_id', Company::current()->id)
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('number', 'like', "%{$search}%")
                ->orWhereHas('item', fn (Builder $item) => $item->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"))))
            ->when($workCenter !== null, fn (Builder $query) => $query->whereHas('operations', fn (Builder $operation) => $operation->where('work_center_id', $workCenter)))
            ->when($due === '14d', fn (Builder $query) => $query->whereBetween('planned_date', [$today->toDateString(), $today->addDays(14)->toDateString()]))
            ->when($due === 'month', fn (Builder $query) => $query->whereBetween('planned_date', [$today->startOfMonth()->toDateString(), $today->endOfMonth()->toDateString()]))
            ->when($due === 'overdue', fn (Builder $query) => $query->where('planned_date', '<', $today->toDateString())->whereIn('status', ProductionOrderStatus::open()))
            ->orderByDesc('planned_date')
            ->orderByDesc('id')
            ->limit(300)
            ->get();
        $costs = $this->canSeeCosts();
        $rows = $orders->map(fn (ProductionOrder $order): array => $this->listRow($order, $costs))->values();
        $open = $rows->whereIn('status', array_map(fn (ProductionOrderStatus $status): string => $status->value, ProductionOrderStatus::open()));
        $short = $rows->where('short', true);
        $weekEnd = $today->endOfWeek(CarbonImmutable::SUNDAY)->toDateString();
        $wip = BigDecimal::zero();

        foreach ($orders as $order) {
            if (in_array($order->status, [ProductionOrderStatus::InProgress, ProductionOrderStatus::Completed], true)) {
                $wip = $wip->plus($this->wipValue($order));
            }
        }

        $counts = [];

        foreach (ProductionOrderStatus::cases() as $status) {
            $counts[$status->value] = $rows->where('status', $status->value)->count();
        }

        return Inertia::render('manufacturing/orders/index', [
            'filters' => ['search' => $search, 'work_center' => $workCenter, 'due' => $due],
            'orders' => $rows->all(),
            'statusCounts' => $counts,
            'kpis' => [
                'open' => $open->count(),
                'short' => $short->count(),
                'short_example' => $short->first()['number'] ?? null,
                'due_this_week' => $open->filter(fn (array $row): bool => $row['planned_date'] >= $today->toDateString() && $row['planned_date'] <= $weekEnd)->count(),
                'wip_value' => $costs ? Format::money($wip) : null,
            ],
            'workCenters' => WorkCenter::query()->where('company_id', Company::current()->id)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (WorkCenter $center): array => ['id' => $center->id, 'code' => $center->code, 'name' => $center->name])->values()->all(),
            'can' => ['create' => Gate::allows('manufacturing.orders.manage')],
        ]);
    }

    public function create(Request $request): Response
    {
        Gate::authorize('manufacturing.orders.manage');

        return Inertia::render('manufacturing/orders/show', [
            'order' => null,
            'materials' => [],
            'operations' => [],
            'outputs' => [],
            'childOrders' => [],
            'cost' => null,
            'options' => $this->options(),
            'defaults' => [
                'item_id' => $this->queryInt($request, 'item'),
                'planned_date' => CarbonImmutable::today()->toDateString(),
                'location_id' => $this->defaultLocationId(),
            ],
            'can' => ['manage' => true, 'complete' => false],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        Gate::authorize('manufacturing.orders.manage');

        $data = $request->validate([
            'item_id' => ['required', 'integer'],
            'planned_qty' => ['required', 'numeric', 'gt:0'],
            'planned_date' => ['required', 'date'],
            'source_location_id' => ['required', 'integer'],
            'output_location_id' => ['required', 'integer'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $order = $this->orders->create($this->actor($request), [
            'item_id' => (int) $data['item_id'],
            'planned_qty' => (string) $data['planned_qty'],
            'planned_date' => (string) $data['planned_date'],
            'source_location_id' => (int) $data['source_location_id'],
            'output_location_id' => (int) $data['output_location_id'],
            'notes' => isset($data['notes']) ? (string) $data['notes'] : null,
        ]);
        Inertia::flash('message', "Production order {$order->number} created as a draft.");

        return to_route('manufacturing.orders.show', $order);
    }

    public function show(ProductionOrder $order): Response
    {
        Gate::authorize('manufacturing.view');
        $this->assertCompany($order);

        $order->load(['item.baseUom', 'bom', 'parent', 'children.item.baseUom', 'materials.item.baseUom', 'materials.childOrder', 'operations.workCenter', 'outputs.lot', 'outputs.document', 'outputs.poster', 'sourceLocation', 'outputLocation', 'consumeLocation', 'creator']);
        $subcontract = $order->isSubcontract();
        $costs = $this->canSeeCosts();
        $uom = $order->item->baseUom->symbol ?? '';
        $precision = $order->item->baseUom->rounding_precision ?? 4;
        $snapshot = $order->bom_snapshot;
        $units = BigDecimal::of($order->produced_qty)->plus($order->scrapped_qty);

        return Inertia::render('manufacturing/orders/show', [
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'status' => $order->status->value,
                'status_label' => $order->status->label(),
                'order_type' => $order->order_type->value,
                'order_type_label' => $order->order_type->label(),
                'subcontract' => $subcontract ? $this->subcontractDetails($order) : null,
                'item' => ['id' => $order->item_id, 'sku' => $order->item->sku ?? '', 'name' => $order->item->name ?? '', 'lot_tracked' => $order->item?->isLotTracked() ?? false, 'has_expiry' => (bool) ($order->item->has_expiry ?? false)],
                'uom' => $uom,
                'planned_qty' => Format::qty($order->planned_qty, $precision),
                'produced_qty' => Format::qty($order->produced_qty, $precision),
                'scrapped_qty' => Format::qty($order->scrapped_qty, $precision),
                'remaining_qty' => Format::raw(BigDecimal::of($order->planned_qty)->minus($order->produced_qty)->isPositive() ? BigDecimal::of($order->planned_qty)->minus($order->produced_qty) : BigDecimal::zero()),
                'planned_date' => $order->planned_date->format('d M Y'),
                'bom' => $snapshot !== null
                    ? ['id' => (int) $snapshot['bom_id'], 'label' => $snapshot['code'].' v'.$snapshot['version'], 'snapshot' => true]
                    : ['id' => $order->bom_id, 'label' => ($order->bom->code ?? '').' v'.($order->bom->version ?? ''), 'snapshot' => false],
                'parent' => $order->parent === null ? null : ['id' => $order->parent->id, 'number' => $order->parent->number],
                'source_location' => $this->locationLabel($order->sourceLocation),
                'output_location' => $this->locationLabel($order->outputLocation),
                'output_location_id' => $order->output_location_id,
                'created_at' => $order->created_at?->format('d M'),
                'released_at' => $order->released_at?->format('d M H:i'),
                'closed_at' => $order->closed_at?->format('d M H:i'),
                'created_by' => $this->userName($order->creator),
                'notes' => $order->notes,
                'variance' => $costs && $order->status === ProductionOrderStatus::Closed ? Format::money($order->variance) : null,
            ],
            'materials' => $order->materials->map(function (ProductionOrderMaterial $material) use ($units, $subcontract): array {
                $item = $material->item;
                $p = max(0, (int) ($item->baseUom->rounding_precision ?? 4));
                $symbol = $item->baseUom->symbol ?? '';
                $consumed = $material->consumption === Consumption::Backflush
                    ? BigDecimal::of($material->backflushed_qty)
                    : BigDecimal::of($material->issued_qty)->minus($material->returned_qty);
                $short = BigDecimal::of($material->required_qty)->minus($material->reserved_qty)->minus($consumed);
                $openToReturn = BigDecimal::of($material->issued_qty)->minus($material->returned_qty)
                    ->minus(BigDecimal::of($material->qty_per_unit)->multipliedBy($units)->toScale($p, RoundingMode::HalfUp));

                return [
                    'id' => $material->id,
                    'item' => $item->name ?? '',
                    'sku' => $item->sku ?? '',
                    'uom' => $symbol,
                    'consumption' => $material->consumption->value,
                    'consumption_label' => $material->consumption === Consumption::Manual ? 'Manual' : 'Backflush',
                    'required' => Format::qty($material->required_qty, $p),
                    'reserved' => Format::qty($material->reserved_qty, $p),
                    'issued' => Format::qty($material->consumption === Consumption::Backflush ? $material->backflushed_qty : $material->issued_qty, $p),
                    'returned' => Format::qty($material->returned_qty, $p),
                    'returnable' => Format::raw(BigDecimal::of($material->issued_qty)->minus($material->returned_qty)),
                    'to_issue' => Format::raw($short->plus($material->reserved_qty)->isPositive() ? $short->plus($material->reserved_qty) : BigDecimal::zero()),
                    // Subcontract receipts consume what was used; components left at the subcontractor are listed separately.
                    'open_to_return' => ! $subcontract && $openToReturn->isPositive() ? Format::qty($openToReturn, $p) : null,
                    'status_label' => $this->materialStatus($material, $short, $p),
                    'status_tone' => $short->isPositive() && $consumed->isZero() ? 'danger' : ($consumed->isPositive() ? 'muted' : 'success'),
                    'child_order' => $material->childOrder === null ? null : ['id' => $material->childOrder->id, 'number' => $material->childOrder->number, 'status_label' => $material->childOrder->status->label()],
                ];
            })->values()->all(),
            'operations' => $order->operations->map(fn ($operation): array => [
                'id' => $operation->id,
                'work_center' => $operation->workCenter->code ?? '',
                'work_center_name' => $operation->workCenter->name ?? '',
                'planned_hours' => Format::qty($operation->planned_hours, 2),
                'actual_hours' => Format::raw($operation->actual_hours),
                'applied_cost' => $costs ? Format::money(BigDecimal::of($operation->applied_labour)->plus($operation->applied_overhead)) : null,
                'has_actual' => BigDecimal::of($operation->actual_hours)->isPositive(),
            ])->values()->all(),
            'outputs' => $order->outputs->map(fn ($output): array => [
                'id' => $output->id,
                'posted_at' => $output->posted_at?->format('d M Y H:i'),
                'good_qty' => Format::qty($output->good_qty, $precision),
                'scrap_qty' => Format::qty($output->scrap_qty, $precision),
                'scrap_kind' => $output->scrap_kind->label(),
                'lot' => $output->lot?->lot_no,
                'qc_hold' => $output->lot !== null && $output->lot->qc_status !== LotStatus::Released,
                'document' => $output->document === null ? null : ['id' => $output->document->id, 'number' => $output->document->number],
                'value' => $costs ? Format::money($output->value) : null,
                'by' => $this->userName($output->poster),
            ])->values()->all(),
            'childOrders' => $order->children->map(fn (ProductionOrder $child): array => [
                'id' => $child->id,
                'number' => $child->number,
                'item' => $child->item->name ?? '',
                'qty' => Format::qty($child->planned_qty, $child->item->baseUom->rounding_precision ?? 4).' '.($child->item->baseUom->symbol ?? ''),
                'status_label' => $child->status->label(),
                'status' => $child->status->value,
            ])->values()->all(),
            'cost' => $costs ? $this->cost($order) : null,
            'options' => $this->options(),
            'defaults' => ['item_id' => null, 'planned_date' => null, 'location_id' => null],
            'can' => [
                // Subcontract orders are driven from Purchasing: only Close stays here.
                'manage' => ! $subcontract && Gate::allows('manufacturing.orders.manage'),
                'complete' => Gate::allows('manufacturing.orders.complete'),
            ],
        ]);
    }

    /** @return array{consume_location: string, purchase_order_line_id: int|null, at_subcontractor: list<array{sku: string, item: string, qty: string, uom: string}>} */
    private function subcontractDetails(ProductionOrder $order): array
    {
        $at = $this->orders->componentsAtSubcontractor($order);
        $items = Item::query()->with('baseUom')->whereIn('id', array_keys($at))->get()->keyBy('id');
        $rows = [];

        foreach ($at as $itemId => $qty) {
            $item = $items->get($itemId);
            $rows[] = [
                'sku' => $item->sku ?? '',
                'item' => $item->name ?? '',
                'qty' => Format::qty($qty, $item->baseUom->rounding_precision ?? 4),
                'uom' => $item->baseUom->symbol ?? '',
            ];
        }

        return [
            'consume_location' => $this->locationLabel($order->consumeLocation),
            'purchase_order_line_id' => $order->purchase_order_line_id,
            'at_subcontractor' => $rows,
        ];
    }

    public function release(Request $request, ProductionOrder $order): RedirectResponse
    {
        return $this->act($request, $order, 'manufacturing.orders.manage', fn (User $user) => $this->orders->release($order, $user), 'Released; materials are reserved.');
    }

    public function issue(Request $request, ProductionOrder $order): RedirectResponse
    {
        Gate::authorize('manufacturing.orders.manage');
        $data = $request->validate([
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.material_id' => ['required', 'integer'],
            'lines.*.qty' => ['nullable', 'numeric', 'min:0'],
        ]);

        return $this->act($request, $order, 'manufacturing.orders.manage', fn (User $user) => $this->orders->issue($order, $user, $this->materialLines($data['lines'])), 'Material issued to production.');
    }

    public function output(Request $request, ProductionOrder $order): RedirectResponse
    {
        Gate::authorize('manufacturing.orders.manage');
        $data = $request->validate([
            'good_qty' => ['nullable', 'numeric', 'min:0'],
            'scrap_qty' => ['nullable', 'numeric', 'min:0'],
            'scrap_kind' => ['nullable', 'in:normal,abnormal'],
            'output_location_id' => ['nullable', 'integer'],
            'expiry_date' => ['nullable', 'date'],
        ]);

        return $this->act($request, $order, 'manufacturing.orders.manage', fn (User $user) => $this->orders->output($order, $user, [
            'good_qty' => isset($data['good_qty']) ? (string) $data['good_qty'] : null,
            'scrap_qty' => isset($data['scrap_qty']) ? (string) $data['scrap_qty'] : null,
            'scrap_kind' => isset($data['scrap_kind']) ? (string) $data['scrap_kind'] : null,
            'output_location_id' => isset($data['output_location_id']) ? (int) $data['output_location_id'] : null,
            'expiry_date' => isset($data['expiry_date']) ? (string) $data['expiry_date'] : null,
        ]), 'Output posted.');
    }

    public function returnMaterial(Request $request, ProductionOrder $order): RedirectResponse
    {
        Gate::authorize('manufacturing.orders.manage');
        $data = $request->validate([
            'return_lines' => ['required', 'array', 'min:1'],
            'return_lines.*.material_id' => ['required', 'integer'],
            'return_lines.*.qty' => ['nullable', 'numeric', 'min:0'],
        ]);

        return $this->act($request, $order, 'manufacturing.orders.manage', fn (User $user) => $this->orders->returnMaterial($order, $user, $this->materialLines($data['return_lines'])), 'Unused material returned.');
    }

    public function hours(Request $request, ProductionOrder $order): RedirectResponse
    {
        Gate::authorize('manufacturing.orders.manage');
        $data = $request->validate([
            'operations' => ['required', 'array', 'min:1'],
            'operations.*.id' => ['required', 'integer'],
            'operations.*.actual_hours' => ['required', 'numeric', 'min:0'],
        ]);
        $operations = array_map(fn (array $row): array => ['id' => (int) $row['id'], 'actual_hours' => (string) $row['actual_hours']], array_values($data['operations']));

        return $this->act($request, $order, 'manufacturing.orders.manage', fn (User $user) => $this->orders->bookHours($order, $user, $operations), 'Hours booked; labour and overhead applied to WIP.');
    }

    public function close(Request $request, ProductionOrder $order): RedirectResponse
    {
        return $this->act($request, $order, 'manufacturing.orders.complete', fn (User $user) => $this->orders->close($order, $user), 'Order closed; cost is final.');
    }

    public function cancel(Request $request, ProductionOrder $order): RedirectResponse
    {
        return $this->act($request, $order, 'manufacturing.orders.manage', fn (User $user) => $this->orders->cancel($order, $user), 'Order cancelled; reservations released.');
    }

    /** @param  callable(User): ProductionOrder  $action */
    private function act(Request $request, ProductionOrder $order, string $permission, callable $action, string $message): RedirectResponse
    {
        Gate::authorize($permission);
        $this->assertCompany($order);

        if ($order->isSubcontract() && $permission !== 'manufacturing.orders.complete') {
            throw new ManufacturingException("{$order->number} is a subcontract order; it is managed from its purchase order.", 'order');
        }

        $action($this->actor($request));
        Inertia::flash('message', "{$order->number}: {$message}");

        return to_route('manufacturing.orders.show', $order);
    }

    /**
     * @param  array<int|string, mixed>  $lines
     * @return list<array{material_id: int, qty: string}>
     */
    private function materialLines(array $lines): array
    {
        $result = [];

        foreach ($lines as $line) {
            if (is_array($line)) {
                $result[] = ['material_id' => (int) ($line['material_id'] ?? 0), 'qty' => (string) ($line['qty'] ?? '0')];
            }
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function listRow(ProductionOrder $order, bool $costs): array
    {
        $uom = $order->item->baseUom->symbol ?? '';
        $precision = $order->item->baseUom->rounding_precision ?? 4;
        $produced = BigDecimal::of($order->produced_qty);
        $qty = $produced->isPositive()
            ? Format::qty($produced, $precision).' / '.Format::qty($order->planned_qty, $precision).' '.$uom
            : Format::qty($order->planned_qty, $precision).' '.$uom;
        $shortage = null;

        if ($order->status === ProductionOrderStatus::Released) {
            foreach ($order->materials as $material) {
                $missing = BigDecimal::of($material->required_qty)->minus($material->reserved_qty)->minus($material->issued_qty)->plus($material->returned_qty)->minus($material->backflushed_qty);

                if ($material->child_order_id === null && $missing->isPositive()) {
                    $shortage = 'Short: '.mb_strtolower($material->item->name ?? '').' '.Format::qty($missing, $material->item->baseUom->rounding_precision ?? 4).' '.($material->item->baseUom->symbol ?? '');

                    break;
                }
            }
        }

        $qcHold = $order->outputs->contains(fn ($output): bool => $output->lot !== null && $output->lot->qc_status !== LotStatus::Released);
        $manual = $order->materials->where('consumption', Consumption::Manual);
        [$note, $tone] = match (true) {
            $shortage !== null => [$shortage, 'danger'],
            $qcHold && $order->status !== ProductionOrderStatus::Closed => ['Output in QC hold', 'warning'],
            $order->status === ProductionOrderStatus::Draft => [$order->parent_id !== null ? 'Child order' : 'Not released', 'muted'],
            $order->isSubcontract() && $order->status === ProductionOrderStatus::Released => ['Components reserved', 'muted'],
            $order->isSubcontract() && $order->status === ProductionOrderStatus::InProgress => ['At subcontractor · received '.Format::qty($produced, $precision), 'muted'],
            $order->status === ProductionOrderStatus::Released => ['Materials reserved', 'muted'],
            $order->status === ProductionOrderStatus::InProgress => ['Issued '.$manual->filter(fn ($m): bool => BigDecimal::of($m->issued_qty)->isPositive())->count().' of '.$manual->count().' · output '.Format::qty($produced, $precision), 'muted'],
            $order->status === ProductionOrderStatus::Closed && $costs => ['Variance '.Format::money($order->variance), 'muted'],
            default => ['', 'muted'],
        };

        return [
            'id' => $order->id,
            'number' => $order->number,
            'item' => $order->item->name ?? '',
            'qty' => $qty,
            'due' => $order->planned_date->format('d M'),
            'planned_date' => $order->planned_date->toDateString(),
            'status' => $order->status->value,
            'status_label' => $order->status->label(),
            'order_type' => $order->order_type->value,
            'order_type_label' => $order->order_type->label(),
            'note' => $note,
            'note_tone' => $tone,
            'short' => $shortage !== null,
        ];
    }

    private function materialStatus(ProductionOrderMaterial $material, BigDecimal $short, int $precision): string
    {
        $issued = BigDecimal::of($material->issued_qty)->plus($material->backflushed_qty);

        if ($issued->isPositive()) {
            $pending = BigDecimal::of($material->required_qty)->minus($issued)->plus($material->returned_qty);

            return $pending->isPositive() ? 'Issued, '.Format::qty($pending, $precision).' pending' : 'Issued';
        }

        if ($material->child_order_id !== null && $short->isPositive()) {
            return 'Made in child order';
        }

        return $short->isPositive() ? 'Short '.Format::qty($short, $precision) : 'Reserved';
    }

    private function wipValue(ProductionOrder $order): BigDecimal
    {
        $value = BigDecimal::of($order->material_cost)->plus($order->labour_cost)->plus($order->overhead_cost)->plus($order->external_cost)
            ->minus($order->output_value)->minus($order->abnormal_scrap_value);

        return $value->isNegative() ? BigDecimal::zero() : $value;
    }

    /** @return array{planned: array<string, string>, actual: array<string, string>} */
    private function cost(ProductionOrder $order): array
    {
        $rollUp = $order->bom_snapshot['rollup'] ?? null;
        $planned = BigDecimal::of($order->planned_qty);
        $outputBase = BigDecimal::of((string) ($order->bom_snapshot['output_base'] ?? '0'));
        $scale = $outputBase->isZero() ? BigDecimal::zero() : $planned->dividedBy($outputBase, 8, RoundingMode::HalfUp);
        $plannedPart = fn (string $key): BigDecimal => is_array($rollUp) ? BigDecimal::of((string) ($rollUp[$key] ?? '0'))->multipliedBy($scale) : BigDecimal::zero();
        $materials = $plannedPart('materials');
        $labour = $plannedPart('labour');
        $overhead = $plannedPart('overhead');
        // Subcontract fee: planned = fee per unit × planned qty, actual = fees charged to the order.
        $external = BigDecimal::of((string) ($order->bom_snapshot['external_unit_cost'] ?? '0'))->multipliedBy($planned);

        return [
            'planned' => [
                'materials' => Format::money($materials),
                'labour' => Format::money($labour),
                'overhead' => Format::money($overhead),
                'external' => Format::money($external),
                'total' => Format::money($materials->plus($labour)->plus($overhead)->plus($external)),
                'unit_cost' => Format::cost((string) ($order->bom_snapshot['planned_unit_cost'] ?? '0')),
            ],
            'actual' => [
                'materials' => Format::money($order->material_cost),
                'labour' => Format::money($order->labour_cost),
                'overhead' => Format::money($order->overhead_cost),
                'external' => Format::money($order->external_cost),
                'total' => Format::money(BigDecimal::of($order->material_cost)->plus($order->labour_cost)->plus($order->overhead_cost)->plus($order->external_cost)),
                'output' => Format::money($order->output_value),
                'wip' => Format::money($this->wipValue($order)),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function options(): array
    {
        $companyId = Company::current()->id;

        return [
            'items' => Bom::query()->with(['item.baseUom'])->where('company_id', $companyId)->where('status', BomStatus::Active)->get()
                ->filter(fn (Bom $bom): bool => $bom->item !== null && $bom->item->status === RecordStatus::Active)
                ->map(fn (Bom $bom): array => [
                    'id' => $bom->item_id,
                    'sku' => $bom->item->sku ?? '',
                    'name' => $bom->item->name ?? '',
                    'uom' => $bom->item->baseUom->symbol ?? '',
                    'bom' => $bom->code.' v'.$bom->version,
                ])->sortBy('sku')->values()->all(),
            'locations' => Location::query()->where('company_id', $companyId)->where('type', LocationType::Internal)->where('status', RecordStatus::Active)->orderBy('code')->get()
                ->map(fn (Location $location): array => ['id' => $location->id, 'label' => $location->code.($location->is_quarantine ? ' (QC hold)' : '')])->values()->all(),
        ];
    }

    private function defaultLocationId(): ?int
    {
        $id = Location::query()->where('company_id', Company::current()->id)->where('type', LocationType::Internal)->where('status', RecordStatus::Active)->where('is_quarantine', false)->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    private function assertCompany(ProductionOrder $order): void
    {
        abort_unless($order->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
