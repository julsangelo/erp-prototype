<?php

namespace App\Manufacturing;

use App\Inventory\AccountResolver;
use App\Inventory\DocumentService;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\LotStatus;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\LotTraceService;
use App\Inventory\PostingService;
use App\Inventory\UomConverter;
use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\Concerns\SubcontractOrders;
use App\Manufacturing\Enums\Consumption;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\Enums\ReservationStatus;
use App\Manufacturing\Enums\ScrapKind;
use App\Manufacturing\Enums\VarianceCause;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\ProductionOrderOperation;
use App\Models\ProductionOrderVariance;
use App\Models\ProductionOutput;
use App\Models\Reservation;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\User;
use App\Models\WorkCenter;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Production order lifecycle: draft → released (BOM snapshot, materials, reservations, child orders)
 * → in progress (first issue) → completed (output ≥ planned) → closed (labour/overhead applied, variance posted).
 * Every stock change goes through PostingService documents whose source is the order.
 *
 * Subcontract orders (order_type subcontract, Purchasing drives them) use the methods of SubcontractOrders instead
 * of release / issue / output / return / hours; cancel and close are shared.
 */
class ProductionOrderService
{
    use SubcontractOrders;

    /** Default accounts for journals that have no stock move (company settings may override by key). */
    public const array ACCOUNTS = [
        'applied_labour' => '5300',
        'applied_overhead' => '5310',
        'production_variance' => '5185',
    ];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
        private readonly BomStructure $structure,
        private readonly ReservationService $reservations,
        private readonly AccountResolver $accounts,
        private readonly LotTraceService $trace,
        private readonly ProductionVarianceCalculator $variances,
        private readonly UomConverter $converter,
    ) {}

    /**
     * @param  array{item_id: int, planned_qty: string, planned_date: string, source_location_id: int, output_location_id: int, notes?: string|null}  $data
     */
    public function create(User $user, array $data, ?ProductionOrder $parent = null): ProductionOrder
    {
        return DB::transaction(function () use ($user, $data, $parent): ProductionOrder {
            $company = Company::current();
            $item = Item::query()->where('company_id', $company->id)->find($data['item_id']);

            if ($item === null || $item->status !== RecordStatus::Active) {
                throw new ManufacturingException('Select an active item.', 'item_id');
            }

            $bom = BomService::activeFor($item->id)
                ?? throw new ManufacturingException("{$item->sku} has no active BOM. Activate a BOM first.", 'item_id');
            $qty = BigDecimal::of($data['planned_qty']);

            if ($qty->isNegativeOrZero()) {
                throw new ManufacturingException('Enter a quantity greater than zero.', 'planned_qty');
            }

            $order = new ProductionOrder([
                'item_id' => $item->id,
                'bom_id' => $bom->id,
                'planned_qty' => (string) $qty->toScale(4, RoundingMode::HalfUp),
                'uom_id' => $item->base_uom_id,
                'source_location_id' => $this->internal($data['source_location_id'], 'source_location_id')->id,
                'output_location_id' => $this->internal($data['output_location_id'], 'output_location_id')->id,
                'wip_location_id' => Location::system(LocationType::Production)->id,
                'planned_date' => CarbonImmutable::parse($data['planned_date'])->toDateString(),
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            ]);
            $order->company_id = $company->id;
            $order->status = ProductionOrderStatus::Draft;
            $order->created_by = $user->id;
            $order->parent_id = $parent?->id;
            $order->number = $parent === null
                ? $this->nextNumber($company->id, CarbonImmutable::today()->year)
                : $parent->number.'-'.(ProductionOrder::query()->where('parent_id', $parent->id)->count() + 1);
            $order->save();

            ActivityLogger::record('production_order.created', $order, "Created production order {$order->number}.");

            return $order->refresh();
        }, attempts: 3);
    }

    /** Copy the ACTIVE BOM into the order, create materials and operations, reserve stock, release child orders. */
    public function release(ProductionOrder $order, User $user): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user): ProductionOrder {
            $order = $this->lock($order);
            $this->assertInHouse($order);

            if ($order->status !== ProductionOrderStatus::Draft) {
                throw new ManufacturingException("{$order->number} is {$order->status->label()}; only a draft can be released.", 'order');
            }

            $bom = BomService::activeFor($order->item_id)
                ?? throw new ManufacturingException('The item has no active BOM.', 'order');
            $bom->load(['lines.component', 'operations', 'outputs', 'outputUom']);
            $rollUp = $this->structure->rollUp($bom);
            $requirements = $this->structure->requirements($bom);
            $planned = BigDecimal::of($order->planned_qty);
            $batches = $rollUp['output_base']->isZero() ? BigDecimal::zero() : $planned->dividedBy($rollUp['output_base'], 8, RoundingMode::HalfUp);
            $centers = WorkCenter::query()->whereIn('id', $bom->operations->pluck('work_center_id'))->get()->keyBy('id');

            $order->bom_id = $bom->id;
            $order->bom_snapshot = [
                'bom_id' => $bom->id,
                'code' => $bom->code,
                'version' => $bom->version,
                'output_qty' => (string) $bom->output_qty,
                'output_uom' => $bom->outputUom->symbol ?? '',
                'output_base' => (string) $rollUp['output_base'],
                'lines' => $bom->lines->map(fn ($line): array => [
                    'component_item_id' => $line->component_item_id,
                    'sku' => $line->component->sku ?? '',
                    'name' => $line->component->name ?? '',
                    'qty_base' => (string) $line->qty_base,
                    'scrap_pct' => (string) $line->scrap_pct,
                    'consumption' => $line->consumption->value,
                    'is_phantom' => $line->is_phantom,
                ])->all(),
                'operations' => $bom->operations->map(fn ($operation): array => [
                    'work_center_id' => $operation->work_center_id,
                    'code' => $centers->get($operation->work_center_id)->code ?? '',
                    'hours_per_batch' => (string) $operation->hours_per_batch,
                ])->all(),
                'outputs' => $bom->outputs->map(fn ($output): array => [
                    'item_id' => $output->item_id,
                    'qty_base' => (string) $output->qty_base,
                    'cost_share_nrv' => (string) $output->cost_share_nrv,
                ])->all(),
                'rollup' => [
                    'materials' => (string) $rollUp['materials'],
                    'labour' => (string) $rollUp['labour'],
                    'overhead' => (string) $rollUp['overhead'],
                    'byproducts' => (string) $rollUp['byproducts'],
                    'total' => (string) $rollUp['total'],
                ],
                'planned_unit_cost' => (string) $rollUp['per_unit'],
            ];
            $order->status = ProductionOrderStatus::Released;
            $order->released_at = now();
            $order->save();

            usort($requirements, fn (array $a, array $b): int => $a['item_id'] <=> $b['item_id']);
            $source = Location::query()->findOrFail($order->source_location_id);
            $subAssemblies = [];

            foreach ($requirements as $index => $requirement) {
                $item = Item::query()->with('baseUom')->findOrFail($requirement['item_id']);
                $required = $this->round($item, $requirement['qty_per_unit']->multipliedBy($planned));
                $material = new ProductionOrderMaterial([
                    'line_no' => $index + 1,
                    'item_id' => $item->id,
                    'consumption' => $requirement['consumption'],
                    'qty_per_unit' => (string) $requirement['qty_per_unit']->toScale(8, RoundingMode::HalfUp),
                    'required_qty' => (string) $required,
                ]);
                $material->production_order_id = $order->id;
                $material->reserved_qty = (string) $this->reservations->reserve($order, $item->id, $source, $required);
                $material->save();

                if ($requirement['sub_bom_id'] !== null && $required->isPositive()) {
                    $subAssemblies[] = [$material, $required];
                }
            }

            foreach ($bom->operations as $operation) {
                $row = new ProductionOrderOperation([
                    'seq' => $operation->seq,
                    'work_center_id' => $operation->work_center_id,
                    'planned_hours' => (string) BigDecimal::of($operation->hours_per_batch)->multipliedBy($batches)->toScale(4, RoundingMode::HalfUp),
                ]);
                $row->production_order_id = $order->id;
                $row->save();
            }

            foreach ($subAssemblies as [$material, $required]) {
                $child = $this->create($user, [
                    'item_id' => $material->item_id,
                    'planned_qty' => (string) $required,
                    'planned_date' => $order->planned_date->toDateString(),
                    'source_location_id' => $order->source_location_id,
                    'output_location_id' => $order->source_location_id,
                ], $order);
                $this->release($child, $user);
                $material->child_order_id = $child->id;
                $material->save();
            }

            ActivityLogger::record('production_order.released', $order, "Released {$order->number} (BOM {$bom->code} v{$bom->version}).");

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Manual issue: production_issue document source → WIP, consuming the order's reservations.
     *
     * @param  list<array{material_id: int, qty: string}>  $lines
     */
    public function issue(ProductionOrder $order, User $user, array $lines): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user, $lines): ProductionOrder {
            $order = $this->lock($order);
            $this->assertRunning($order, 'issue material to');
            $requested = $this->requestedLines($order, $lines, 'lines');

            if ($requested === []) {
                throw new ManufacturingException('Enter a quantity to issue.', 'lines');
            }

            $values = $this->postConsumption($order, $user, $requested, $order->number.' issue');

            foreach ($requested as [$material, $qty]) {
                $material->issued_qty = (string) BigDecimal::of($material->issued_qty)->plus($qty)->toScale(4);
                $material->issued_value = (string) BigDecimal::of($material->issued_value)->plus($values[$material->id] ?? BigDecimal::zero())->toScale(4, RoundingMode::HalfUp);
                $material->save();
            }

            $this->syncReserved($order);

            if ($order->status === ProductionOrderStatus::Released) {
                $order->status = ProductionOrderStatus::InProgress;
            }

            $this->refreshMaterialCost($order);
            $order->save();
            ActivityLogger::record('production_order.issued', $order, "Issued material to {$order->number}.");

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Record output: backflush, production_output at the snapshot's planned unit cost, abnormal scrap journal.
     *
     * @param  array{good_qty?: string|null, scrap_qty?: string|null, scrap_kind?: string|null, output_location_id?: int|null, expiry_date?: string|null}  $data
     */
    public function output(ProductionOrder $order, User $user, array $data): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user, $data): ProductionOrder {
            $order = $this->lock($order);
            $this->assertRunning($order, 'post output for');
            $good = BigDecimal::of($this->decimal($data['good_qty'] ?? null));
            $scrap = BigDecimal::of($this->decimal($data['scrap_qty'] ?? null));
            $kind = ScrapKind::tryFrom((string) ($data['scrap_kind'] ?? '')) ?? ScrapKind::Normal;

            if ($good->isNegative() || $scrap->isNegative() || $good->plus($scrap)->isZero()) {
                throw new ManufacturingException('Enter a good or scrap quantity greater than zero.', 'good_qty');
            }

            $item = Item::query()->with('baseUom')->findOrFail($order->item_id);
            $snapshot = $order->bom_snapshot ?? [];
            // Phase 4A: standard cost items post output (and abnormal scrap) at standard; others at the planned cost.
            $unitCost = $this->variances->isStandard($item)
                ? BigDecimal::of((string) $item->standard_cost)->toScale(6, RoundingMode::HalfUp)
                : BigDecimal::of((string) ($snapshot['planned_unit_cost'] ?? '0'))->toScale(6, RoundingMode::HalfUp);
            $outputBase = BigDecimal::of((string) ($snapshot['output_base'] ?? '0'));
            $outputLocation = isset($data['output_location_id']) ? $this->internal((int) $data['output_location_id'], 'output_location_id') : Location::query()->findOrFail($order->output_location_id);
            $sequence = $order->outputs()->count() + 1;

            // 1. Backflush: qty per output unit × (good + scrap), same transaction.
            $backflush = [];

            foreach ($order->materials()->with('item.baseUom')->get() as $material) {
                if ($material->consumption !== Consumption::Backflush || $material->item === null) {
                    continue;
                }

                $qty = $this->round($material->item, BigDecimal::of($material->qty_per_unit)->multipliedBy($good->plus($scrap)));

                if ($qty->isPositive()) {
                    $backflush[] = [$material, $qty];
                }
            }

            $backflushDocument = null;

            if ($backflush !== []) {
                $values = $this->postConsumption($order, $user, $backflush, $order->number.' backflush', $backflushDocument);

                foreach ($backflush as [$material, $qty]) {
                    $material->backflushed_qty = (string) BigDecimal::of($material->backflushed_qty)->plus($qty)->toScale(4);
                    $material->backflushed_value = (string) BigDecimal::of($material->backflushed_value)->plus($values[$material->id] ?? BigDecimal::zero())->toScale(4, RoundingMode::HalfUp);
                    $material->save();
                }
            }

            // 2. Output document: WIP → output location at planned unit cost (+ by-products at NRV).
            $lines = [];
            $lotNo = null;

            if ($good->isPositive()) {
                $lotNo = $item->isLotTracked() ? $order->number.'-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT) : null;
                $lines[] = $this->outputLine($item, $good, $unitCost, $outputLocation, $lotNo, $data['expiry_date'] ?? null);

                foreach ($snapshot['outputs'] ?? [] as $byProduct) {
                    $byItem = Item::query()->with('baseUom')->find((int) $byProduct['item_id']);

                    if ($byItem === null || $outputBase->isZero()) {
                        continue;
                    }

                    $byQty = $this->round($byItem, BigDecimal::of((string) $byProduct['qty_base'])->multipliedBy($good)->dividedBy($outputBase, 8, RoundingMode::HalfUp));

                    if ($byQty->isPositive()) {
                        $byLot = $byItem->isLotTracked() ? $order->number.'-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT) : null;
                        $lines[] = $this->outputLine($byItem, $byQty, BigDecimal::of((string) $byProduct['cost_share_nrv']), $outputLocation, $byLot, null);
                    }
                }
            }

            $document = null;
            $mainValue = BigDecimal::zero();
            $byValue = BigDecimal::zero();
            $lotId = null;

            if ($lines !== []) {
                $document = $this->documents->createDraft($user, DocumentType::ProductionOutput, [
                    'posting_date' => CarbonImmutable::today()->toDateString(),
                    'reference' => $order->number,
                    'to_location_id' => $outputLocation->id,
                    'lines' => $lines,
                ], $order);
                $document = $this->posting->post($document, $user, (string) Str::uuid());
                $this->trace->blockFromComponents($document);

                foreach (StockMove::query()->where('document_id', $document->id)->get() as $move) {
                    if ($move->item_id === $item->id) {
                        $mainValue = $mainValue->plus($move->total_cost);
                        $lotId ??= $move->lot_id;
                    } else {
                        $byValue = $byValue->plus($move->total_cost);
                    }
                }
            }

            // 3. Abnormal scrap is expensed at planned unit cost: Dr Inventory loss / Cr WIP. Normal scrap stays in WIP.
            $scrapValue = BigDecimal::zero();

            if ($scrap->isPositive() && $kind === ScrapKind::Abnormal) {
                $scrapValue = $scrap->multipliedBy($unitCost)->toScale(4, RoundingMode::HalfUp);
                $this->journal($order, $this->accounts->code($item, AccountRole::Loss), $this->accounts->code($item, AccountRole::Wip), $scrapValue, "{$order->number} abnormal scrap", $document?->id);
            }

            $output = new ProductionOutput([
                'good_qty' => (string) $good->toScale(4),
                'scrap_qty' => (string) $scrap->toScale(4),
                'scrap_kind' => $kind,
                'lot_id' => $lotId,
                'document_id' => $document?->id,
                'backflush_document_id' => $backflushDocument?->id,
                'unit_cost' => (string) $unitCost,
                'value' => (string) $mainValue->toScale(4, RoundingMode::HalfUp),
                'scrap_value' => (string) $scrapValue,
                'posted_by' => $user->id,
                'posted_at' => now(),
            ]);
            $output->production_order_id = $order->id;
            $output->save();

            $order->produced_qty = (string) BigDecimal::of($order->produced_qty)->plus($good)->toScale(4);
            $order->scrapped_qty = (string) BigDecimal::of($order->scrapped_qty)->plus($scrap)->toScale(4);
            $order->output_value = (string) BigDecimal::of($order->output_value)->plus($mainValue)->plus($byValue)->toScale(4, RoundingMode::HalfUp);
            $order->abnormal_scrap_value = (string) BigDecimal::of($order->abnormal_scrap_value)->plus($scrapValue)->toScale(4);

            if (BigDecimal::of($order->produced_qty)->isGreaterThanOrEqualTo($order->planned_qty)) {
                $order->status = ProductionOrderStatus::Completed;
            } elseif ($order->status === ProductionOrderStatus::Released) {
                $order->status = ProductionOrderStatus::InProgress;
            }

            $this->refreshMaterialCost($order);
            $order->save();
            $this->syncReserved($order);

            ActivityLogger::record('production_order.output', $order, "Posted output of {$order->number}: ".Str::of((string) $good)->rtrim('0')->rtrim('.').' good'.($lotNo !== null ? ", lot {$lotNo}" : '').'.');

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Return unused material: production_return document WIP → source location.
     *
     * @param  list<array{material_id: int, qty: string}>  $lines
     */
    public function returnMaterial(ProductionOrder $order, User $user, array $lines): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user, $lines): ProductionOrder {
            $order = $this->lock($order);
            $this->assertRunning($order, 'return material from');
            $requested = $this->requestedLines($order, $lines, 'return_lines');

            if ($requested === []) {
                throw new ManufacturingException('Enter a quantity to return.', 'return_lines');
            }

            $docLines = [];
            $lineMaterial = [];

            foreach ($requested as $index => [$material, $qty]) {
                $open = BigDecimal::of($material->issued_qty)->minus($material->returned_qty);
                $item = $material->item ?? Item::query()->findOrFail($material->item_id);

                if ($qty->isGreaterThan($open)) {
                    throw new ManufacturingException("Only {$this->plain($open)} of {$item->sku} was issued and not returned.", "return_lines.{$index}.qty");
                }

                foreach ($this->returnLots($order, $item, $qty) as [$lot, $lotQty]) {
                    $docLines[] = [
                        'item_id' => $item->id,
                        'qty' => (string) $lotQty,
                        'uom_id' => $item->base_uom_id,
                        'to_location_id' => $order->source_location_id,
                        'lot_id' => $lot?->id,
                        'lot_no' => $lot?->lot_no,
                    ];
                    $lineMaterial[count($docLines)] = $material;
                }
            }

            $document = $this->documents->createDraft($user, DocumentType::ProductionReturn, [
                'posting_date' => CarbonImmutable::today()->toDateString(),
                'reference' => $order->number,
                'to_location_id' => $order->source_location_id,
                'lines' => $docLines,
            ], $order);
            $document = $this->posting->post($document, $user, (string) Str::uuid());
            $values = $this->valuesByMaterial($document, $lineMaterial);

            foreach ($requested as [$material, $qty]) {
                $material->returned_qty = (string) BigDecimal::of($material->returned_qty)->plus($qty)->toScale(4);
                $material->returned_value = (string) BigDecimal::of($material->returned_value)->plus($values[$material->id] ?? BigDecimal::zero())->toScale(4, RoundingMode::HalfUp);
                $material->save();
            }

            $this->refreshMaterialCost($order);
            $order->save();
            ActivityLogger::record('production_order.returned', $order, "Returned unused material of {$order->number} ({$document->number}).");

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Book actual hours per operation. The change in hours is applied to WIP right away:
     * Dr WIP / Cr Applied labour (hours × cost per hour) and Dr WIP / Cr Applied overhead (hours × overhead per hour).
     *
     * @param  list<array{id: int, actual_hours: string}>  $operations
     */
    public function bookHours(ProductionOrder $order, User $user, array $operations): ProductionOrder
    {
        return DB::transaction(function () use ($order, $operations): ProductionOrder {
            $order = $this->lock($order);
            $this->assertRunning($order, 'book hours on');
            $rows = $order->operations()->with('workCenter')->get()->keyBy('id');

            foreach ($operations as $index => $input) {
                $operation = $rows->get((int) $input['id']) ?? throw new ManufacturingException('Unknown operation.', "operations.{$index}.id");
                $hours = BigDecimal::of($this->decimal($input['actual_hours']));

                if ($hours->isNegative()) {
                    throw new ManufacturingException('Hours cannot be negative.', "operations.{$index}.actual_hours");
                }

                $operation->actual_hours = (string) $hours->toScale(4, RoundingMode::HalfUp);
                $this->applyHours($order, $operation, $hours);
            }

            $this->totalApplied($order);
            $order->save();
            ActivityLogger::record('production_order.hours', $order, "Booked hours on {$order->number}.");

            return $order->refresh();
        }, attempts: 3);
    }

    /** Close a completed order: refuse open material, apply unbooked labour/overhead, post the variance. */
    public function close(ProductionOrder $order, User $user): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user): ProductionOrder {
            $order = $this->lock($order);

            if ($order->status !== ProductionOrderStatus::Completed) {
                throw new ManufacturingException("{$order->number} is {$order->status->label()}; only a completed order can be closed.", 'order');
            }

            $units = BigDecimal::of($order->produced_qty)->plus($order->scrapped_qty);
            $open = [];

            if ($order->isSubcontract() && ($left = $this->componentsAtSubcontractorText($order)) !== '') {
                throw new ManufacturingException("Return or write off components still at the subcontractor before closing ({$left}).", 'order');
            }

            // Subcontract receipts consume exactly what the subcontractor used: nothing is left to return to stock.
            foreach ($order->isSubcontract() ? [] : $order->materials()->with('item.baseUom')->get() as $material) {
                if ($material->consumption !== Consumption::Manual || $material->item === null) {
                    continue;
                }

                $used = $this->round($material->item, BigDecimal::of($material->qty_per_unit)->multipliedBy($units));
                $left = BigDecimal::of($material->issued_qty)->minus($material->returned_qty)->minus($used);

                if ($left->isPositive()) {
                    $open[] = "{$material->item->sku} {$this->plain($left)} {$material->item->baseUom?->symbol}";
                }
            }

            if ($open !== []) {
                throw new ManufacturingException('Return unused material before closing ('.implode(', ', $open).').', 'order');
            }

            // Operations without booked hours get their planned hours scaled to the output.
            $planned = BigDecimal::of($order->planned_qty);

            foreach ($order->operations()->with('workCenter')->get() as $operation) {
                if (BigDecimal::of($operation->actual_hours)->isZero() && BigDecimal::of($operation->applied_hours)->isZero() && $planned->isPositive()) {
                    $hours = BigDecimal::of($operation->planned_hours)->multipliedBy(BigDecimal::of($order->produced_qty))->dividedBy($planned, 4, RoundingMode::HalfUp);
                    $operation->actual_hours = (string) $hours;
                    $this->applyHours($order, $operation, $hours);
                }
            }

            $this->totalApplied($order);
            $this->refreshMaterialCost($order);
            // Subcontract fees actually charged (receipts + price differences while open) are part of the actual cost.
            $actual = BigDecimal::of($order->material_cost)->plus($order->labour_cost)->plus($order->overhead_cost)->plus($order->external_cost);
            $variance = $actual->minus($order->output_value)->minus($order->abnormal_scrap_value)->toScale(4, RoundingMode::HalfUp);
            $item = Item::query()->findOrFail($order->item_id);
            $this->postVariances($order, $item, $variance);

            $this->reservations->releaseAll($order);
            $this->syncReserved($order);

            $order->variance = (string) $variance;
            $order->status = ProductionOrderStatus::Closed;
            $order->closed_at = now();
            $order->closed_by = $user->id;
            $order->save();

            ActivityLogger::record('production_order.closed', $order, "Closed {$order->number}; variance {$this->plain($variance)}.");

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Cancel a draft or released order that has no stock moves yet; reservations and child orders are released.
     *
     * A subcontract order that was started (components sent) can also be cancelled when nothing was received
     * (produced and scrapped are 0) and nothing is left at the subcontractor (all returned or written off). Fees
     * added while it was open sit in WIP; they move to production variance (Dr 5185 / Cr WIP, reversed when negative)
     * with a SubcontractFee variance row.
     */
    public function cancel(ProductionOrder $order, User $user): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user): ProductionOrder {
            $order = $this->lock($order);
            $subcontract = $order->isSubcontract();
            $started = $subcontract && $order->status === ProductionOrderStatus::InProgress;

            if (! $started && ! in_array($order->status, [ProductionOrderStatus::Draft, ProductionOrderStatus::Released], true)) {
                throw new ManufacturingException("{$order->number} is {$order->status->label()} and cannot be cancelled.", 'order');
            }

            if ($subcontract && ($started || $this->hasSubcontractDocuments($order))) {
                if (BigDecimal::of($order->produced_qty)->isPositive() || BigDecimal::of($order->scrapped_qty)->isPositive()) {
                    throw new ManufacturingException("{$order->number} already received output; close it instead.", 'order');
                }

                if (($left = $this->componentsAtSubcontractorText($order)) !== '') {
                    throw new ManufacturingException("Return or write off components still at the subcontractor before cancelling {$order->number} ({$left}).", 'order');
                }
            }

            if ($subcontract && ! BigDecimal::of($order->external_cost)->isZero()) {
                $this->posting->assertPostingDate(CarbonImmutable::today(), $user, InventorySetting::current());
                $item = Item::query()->findOrFail($order->item_id);
                $wip = $this->accounts->code($item, AccountRole::Wip);
                $variance = VarianceAccounts::code(VarianceAccounts::PRODUCTION_VARIANCE);
                $amount = BigDecimal::of($order->external_cost);
                $memo = "{$order->number} cancelled with no output";
                $amount->isPositive()
                    ? $this->journal($order, $variance, $wip, $amount, $memo)
                    : $this->journal($order, $wip, $variance, $amount->abs(), $memo);

                ProductionOrderVariance::query()->create([
                    'company_id' => $order->company_id,
                    'production_order_id' => $order->id,
                    'cause' => VarianceCause::SubcontractFee,
                    'account' => $variance,
                    'amount' => (string) $amount->toScale(4),
                    'detail' => 'Cancelled with no output',
                ]);
                $order->variance = (string) $amount->toScale(4);
            }

            $this->reservations->releaseAll($order);
            $this->syncReserved($order);

            foreach ($order->children()->get() as $child) {
                if (in_array($child->status, [ProductionOrderStatus::Draft, ProductionOrderStatus::Released], true)) {
                    $this->cancel($child, $user);
                }
            }

            $order->status = ProductionOrderStatus::Cancelled;
            $order->save();
            ActivityLogger::record('production_order.cancelled', $order, "Cancelled {$order->number}.");

            return $order->refresh();
        }, attempts: 3);
    }

    // ----------------------------------------------------------------------------------------- helpers

    private function lock(ProductionOrder $order): ProductionOrder
    {
        return ProductionOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function assertRunning(ProductionOrder $order, string $action): void
    {
        $this->assertInHouse($order);

        if (! $order->status->isRunning()) {
            throw new ManufacturingException("{$order->number} is {$order->status->label()}; you cannot {$action} it.", 'order');
        }
    }

    /** Subcontract orders move material only through the subcontract methods (Purchasing drives them). */
    private function assertInHouse(ProductionOrder $order): void
    {
        if ($order->isSubcontract()) {
            throw new ManufacturingException("{$order->number} is a subcontract order; it is managed from its purchase order.", 'order');
        }
    }

    /**
     * @param  list<array{material_id: int, qty: string}>  $lines
     * @return list<array{0: ProductionOrderMaterial, 1: BigDecimal}>
     */
    private function requestedLines(ProductionOrder $order, array $lines, string $field): array
    {
        $materials = $order->materials()->with('item.baseUom')->get()->keyBy('id');
        $requested = [];

        foreach ($lines as $index => $line) {
            $qty = BigDecimal::of($this->decimal($line['qty']));

            if ($qty->isZero()) {
                continue;
            }

            $material = $materials->get((int) $line['material_id']) ?? throw new ManufacturingException('Unknown material line.', "{$field}.{$index}.material_id");

            if ($qty->isNegative()) {
                throw new ManufacturingException('Quantities cannot be negative.', "{$field}.{$index}.qty");
            }

            $requested[] = [$material, $qty->toScale(4, RoundingMode::HalfUp)];
        }

        return $requested;
    }

    /**
     * Post one production_issue document for the given material quantities, picking lots
     * (this order's reserved lots first, then earliest expiry). Returns the issued value per material id.
     *
     * @param  list<array{0: ProductionOrderMaterial, 1: BigDecimal}>  $requested
     *
     * @param-out StockDocument $document
     *
     * @return array<int, BigDecimal>
     */
    private function postConsumption(ProductionOrder $order, User $user, array $requested, string $reference, ?StockDocument &$document = null): array
    {
        $docLines = [];
        $lineMaterial = [];

        foreach ($requested as [$material, $qty]) {
            $item = $material->item ?? Item::query()->with('baseUom')->findOrFail($material->item_id);

            foreach ($this->issueLots($order, $item, $qty) as [$lotId, $lotQty]) {
                $docLines[] = [
                    'item_id' => $item->id,
                    'qty' => (string) $lotQty,
                    'uom_id' => $item->base_uom_id,
                    'from_location_id' => $order->source_location_id,
                    'lot_id' => $lotId,
                ];
                $lineMaterial[count($docLines)] = $material;
            }
        }

        $document = $this->documents->createDraft($user, DocumentType::ProductionIssue, [
            'posting_date' => CarbonImmutable::today()->toDateString(),
            'reference' => $reference,
            'from_location_id' => $order->source_location_id,
            'lines' => $docLines,
        ], $order);
        $document = $this->posting->post($document, $user, (string) Str::uuid());

        return $this->valuesByMaterial($document, $lineMaterial);
    }

    /**
     * @param  array<int, ProductionOrderMaterial>  $lineMaterial  line_no => material
     * @return array<int, BigDecimal> material id => value
     */
    private function valuesByMaterial(StockDocument $document, array $lineMaterial): array
    {
        $lineNumbers = $document->lines()->pluck('line_no', 'id');
        $values = [];

        foreach (StockMove::query()->where('document_id', $document->id)->get() as $move) {
            $material = $lineMaterial[(int) ($lineNumbers[$move->document_line_id] ?? 0)] ?? null;

            if ($material !== null) {
                $values[$material->id] = ($values[$material->id] ?? BigDecimal::zero())->plus($move->total_cost);
            }
        }

        return $values;
    }

    /**
     * Lots to issue from at the order's source location. Non-lot items: one chunk without lot.
     *
     * @return list<array{0: int|null, 1: BigDecimal}>
     */
    private function issueLots(ProductionOrder $order, Item $item, BigDecimal $qty): array
    {
        if (! $item->isLotTracked()) {
            return [[null, $qty]];
        }

        $own = [];

        foreach (Reservation::query()
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->id)
            ->where('item_id', $item->id)
            ->where('location_id', $order->source_location_id)
            ->where('status', ReservationStatus::Open)
            ->get() as $reservation) {
            $own[$reservation->lot_key] = ($own[$reservation->lot_key] ?? BigDecimal::zero())->plus($reservation->qty);
        }

        $balances = StockBalance::query()
            ->with('lot')
            ->where('item_id', $item->id)
            ->where('location_id', $order->source_location_id)
            ->where('qty_on_hand', '>', 0)
            ->get()
            ->filter(fn (StockBalance $balance): bool => $balance->lot !== null && $balance->lot->qc_status === LotStatus::Released)
            ->sortBy(fn (StockBalance $balance): string => (isset($own[$balance->lot_key]) ? '0' : '1').($balance->lot?->expiry_date?->format('Y-m-d') ?? '9999-12-31').str_pad((string) $balance->lot_key, 12, '0', STR_PAD_LEFT));

        $chunks = [];
        $remaining = $qty;

        foreach ($balances as $balance) {
            if ($remaining->isNegativeOrZero()) {
                break;
            }

            $usable = BigDecimal::of($balance->qty_on_hand)->minus($balance->qty_reserved)->plus($own[$balance->lot_key] ?? BigDecimal::zero());

            if ($usable->isNegativeOrZero()) {
                continue;
            }

            $take = $usable->isLessThan($remaining) ? $usable : $remaining;
            $chunks[] = [$balance->lot_id, $take];
            $remaining = $remaining->minus($take);
        }

        if ($remaining->isPositive()) {
            throw new ManufacturingException("Not enough released stock of {$item->sku} at the source location: {$this->plain($qty->minus($remaining))} available, {$this->plain($qty)} needed.", 'lines');
        }

        return $chunks;
    }

    /**
     * Lots to return to: what this order issued per lot, minus what it already returned (latest lots first).
     *
     * @return list<array{0: Lot|null, 1: BigDecimal}>
     */
    private function returnLots(ProductionOrder $order, Item $item, BigDecimal $qty): array
    {
        if (! $item->isLotTracked()) {
            return [[null, $qty]];
        }

        $documentIds = StockDocument::query()
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->id)
            ->pluck('id');
        $net = [];

        foreach (StockMove::query()->whereIn('document_id', $documentIds)->where('item_id', $item->id)->orderBy('id')->get() as $move) {
            $sign = $move->to_location_id === $order->wip_location_id ? 1 : ($move->from_location_id === $order->wip_location_id ? -1 : 0);
            $net[(int) $move->lot_id] = ($net[(int) $move->lot_id] ?? BigDecimal::zero())->plus(BigDecimal::of($move->qty_base)->multipliedBy($sign));
        }

        $chunks = [];
        $remaining = $qty;

        foreach (array_reverse($net, true) as $lotId => $open) {
            if ($remaining->isNegativeOrZero() || $open->isNegativeOrZero()) {
                continue;
            }

            $take = $open->isLessThan($remaining) ? $open : $remaining;
            $chunks[] = [Lot::query()->find($lotId), $take];
            $remaining = $remaining->minus($take);
        }

        if ($remaining->isPositive()) {
            throw new ManufacturingException("Only {$this->plain($qty->minus($remaining))} of {$item->sku} can be returned.", 'return_lines');
        }

        return $chunks;
    }

    /** @return array{item_id: int, qty: string, uom_id: int, to_location_id: int, lot_no: string|null, expiry_date: string|null, unit_cost: string} */
    private function outputLine(Item $item, BigDecimal $qty, BigDecimal $unitCost, Location $location, ?string $lotNo, ?string $expiry): array
    {
        $expiryDate = null;

        if ($item->isLotTracked() && $item->has_expiry) {
            $expiryDate = $expiry !== null && $expiry !== ''
                ? CarbonImmutable::parse($expiry)->toDateString()
                : ($item->shelf_life_days !== null ? CarbonImmutable::today()->addDays($item->shelf_life_days)->toDateString() : null);

            if ($expiryDate === null) {
                throw new ManufacturingException("Enter the expiry date of the output lot ({$item->sku} has no shelf life).", 'expiry_date');
            }
        }

        return [
            'item_id' => $item->id,
            'qty' => (string) $qty,
            'uom_id' => $item->base_uom_id,
            'to_location_id' => $location->id,
            'lot_no' => $lotNo,
            'expiry_date' => $expiryDate,
            'unit_cost' => (string) $unitCost->toScale(6, RoundingMode::HalfUp),
        ];
    }

    private function applyHours(ProductionOrder $order, ProductionOrderOperation $operation, BigDecimal $hours): void
    {
        $center = $operation->workCenter ?? WorkCenter::query()->findOrFail($operation->work_center_id);
        $delta = $hours->minus($operation->applied_hours);

        if (! $delta->isZero()) {
            $item = Item::query()->findOrFail($order->item_id);
            $wip = $this->accounts->code($item, AccountRole::Wip);
            $labour = $delta->multipliedBy($center->cost_per_hour)->toScale(4, RoundingMode::HalfUp);
            $overhead = $delta->multipliedBy($center->overhead_per_hour)->toScale(4, RoundingMode::HalfUp);

            foreach ([[$labour, 'applied_labour', 'labour'], [$overhead, 'applied_overhead', 'overhead']] as [$amount, $account, $label]) {
                $memo = "{$order->number} {$center->code} applied {$label}";
                $amount->isPositive()
                    ? $this->journal($order, $wip, $this->account($account), $amount, $memo)
                    : $this->journal($order, $this->account($account), $wip, $amount->abs(), $memo);
            }

            $operation->applied_labour = (string) BigDecimal::of($operation->applied_labour)->plus($labour)->toScale(4);
            $operation->applied_overhead = (string) BigDecimal::of($operation->applied_overhead)->plus($overhead)->toScale(4);
        }

        $operation->applied_hours = (string) $hours->toScale(4, RoundingMode::HalfUp);
        $operation->save();
    }

    private function totalApplied(ProductionOrder $order): void
    {
        $order->labour_cost = (string) BigDecimal::of((string) ($order->operations()->sum('applied_labour') ?: '0'))->toScale(4, RoundingMode::HalfUp);
        $order->overhead_cost = (string) BigDecimal::of((string) ($order->operations()->sum('applied_overhead') ?: '0'))->toScale(4, RoundingMode::HalfUp);
    }

    private function refreshMaterialCost(ProductionOrder $order): void
    {
        $total = BigDecimal::zero();

        foreach ($order->materials()->get() as $material) {
            $total = $total->plus($material->issued_value)->minus($material->returned_value)->plus($material->backflushed_value);
        }

        $order->material_cost = (string) $total->toScale(4, RoundingMode::HalfUp);
    }

    /** reserved_qty on each material = open reservations of the order for that item. */
    private function syncReserved(ProductionOrder $order): void
    {
        $open = $this->reservations->openByItem($order);

        foreach ($order->materials()->get() as $material) {
            $material->reserved_qty = (string) ($open[$material->item_id] ?? BigDecimal::zero())->toScale(4);
            $material->save();
        }
    }

    /**
     * Phase 4A: one journal per variance cause against WIP (standard cost output: 5181–5184; other output: one
     * production variance), stored as production_order_variances rows.
     */
    private function postVariances(ProductionOrder $order, Item $item, BigDecimal $variance): void
    {
        $wip = $this->accounts->code($item, AccountRole::Wip);

        foreach ($this->variances->split($order, $item, $variance) as $row) {
            $account = $row['cause'] === VarianceCause::Production ? $this->account('production_variance') : $row['account'];
            $memo = "{$order->number} {$row['cause']->label()} variance";
            $row['amount']->isPositive()
                ? $this->journal($order, $account, $wip, $row['amount'], $memo)
                : $this->journal($order, $wip, $account, $row['amount']->abs(), $memo);

            ProductionOrderVariance::query()->create([
                'company_id' => $order->company_id,
                'production_order_id' => $order->id,
                'cause' => $row['cause'],
                'account' => $account,
                'amount' => (string) $row['amount'],
                'detail' => $row['detail'] === null ? null : mb_substr($row['detail'], 0, 250),
            ]);
        }
    }

    private function journal(
        ProductionOrder $order,
        string $debit,
        string $credit,
        BigDecimal $amount,
        string $memo,
        ?int $documentId = null,
        ?CarbonImmutable $date = null,
        ?string $sourceType = null,
        ?int $sourceId = null,
    ): ?InventoryJournalEntry {
        if ($amount->isZero()) {
            return null;
        }

        return InventoryJournalEntry::query()->create([
            'company_id' => $order->company_id,
            'stock_document_id' => $documentId,
            'production_order_id' => $order->id,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'entry_date' => ($date ?? CarbonImmutable::today())->toDateString(),
            'debit_account' => $debit,
            'credit_account' => $credit,
            'amount' => (string) $amount->toScale(4, RoundingMode::HalfUp),
            'memo' => mb_substr($memo, 0, 250),
            'status' => JournalStatus::Pending,
        ]);
    }

    private function account(string $key): string
    {
        $stored = InventorySetting::current()->default_accounts ?? [];
        $value = $stored[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : self::ACCOUNTS[$key];
    }

    private function internal(int $id, string $field): Location
    {
        $location = Location::query()
            ->where('company_id', Company::current()->id)
            ->where('type', LocationType::Internal)
            ->where('status', RecordStatus::Active)
            ->find($id);

        return $location ?? throw new ManufacturingException('Choose an active warehouse location.', $field);
    }

    private function round(Item $item, BigDecimal $qty): BigDecimal
    {
        $precision = max(0, min(4, $item->baseUom->rounding_precision ?? 4));

        return $qty->toScale($precision, RoundingMode::HalfUp)->toScale(4);
    }

    private function decimal(mixed $value): string
    {
        $value = is_string($value) || is_numeric($value) ? trim((string) $value) : '';

        return is_numeric($value) ? $value : '0';
    }

    private function plain(BigDecimal $value): string
    {
        return (string) $value->strippedOfTrailingZeros();
    }

    private function nextNumber(int $companyId, int $year): string
    {
        $now = now();
        DB::table('document_sequences')->insertOrIgnore([
            'company_id' => $companyId,
            'prefix' => 'MO',
            'year' => $year,
            'next_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $row = DB::table('document_sequences')->where('company_id', $companyId)->where('prefix', 'MO')->where('year', $year)->lockForUpdate()->first();
        $number = (int) ($row->next_number ?? 1);
        DB::table('document_sequences')->where('company_id', $companyId)->where('prefix', 'MO')->where('year', $year)->update(['next_number' => $number + 1, 'updated_at' => $now]);

        return sprintf('MO-%d-%04d', $year, $number);
    }
}
