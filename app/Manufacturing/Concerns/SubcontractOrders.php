<?php

namespace App\Manufacturing\Concerns;

use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\PostingAction;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\Tracking;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\Enums\BomStatus;
use App\Manufacturing\Enums\Consumption;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\Enums\ProductionOrderType;
use App\Manufacturing\Enums\ScrapKind;
use App\Manufacturing\Enums\VarianceCause;
use App\Manufacturing\ExternalCostResult;
use App\Manufacturing\ManufacturingException;
use App\Models\Bom;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\PostingRequest;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\ProductionOrderVariance;
use App\Models\ProductionOutput;
use App\Models\ReasonCode;
use App\Models\StockDocument;
use App\Models\StockMove;
use App\Models\Uom;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Subcontract production orders (Purchasing drives them; none of these methods checks permissions).
 *
 * The order is created released: BOM snapshot, materials (BOM × qty + scrap %) and reservations at the source
 * location, planned unit cost = material roll-up per unit + the external (subcontract fee) unit cost. Sub-assemblies
 * get no child orders: they are components to send like any other. Operations, labour and overhead do not apply
 * (the subcontractor's fee replaces them), and by-products are not received.
 *
 * Components travel source → consume location (the supplier's subcontractor location) on TR transfers linked to the
 * order; what is at the subcontractor for the order is derived from the posted moves of the order's documents at
 * the consume location (sent − returned − consumed by receipts − written off), so it cannot drift. A receipt posts
 * in ONE transaction: production issue at the consume location (Dr WIP / Cr Inventory at the moving average), the
 * fee journal (Dr WIP / Cr the caller's account) and production output into stock at the planned unit cost.
 *
 * Every posting method takes an idempotency key and records one posting_requests row (action subcontract or
 * external_cost); the same key again returns the earlier result without writing anything, a different payload under
 * the same key is refused. The order row is locked first, so two calls for the same order serialise.
 */
trait SubcontractOrders
{
    /**
     * @param  array{item_id: int, bom_id: int, planned_qty: string, uom_id?: int|null, planned_date: string, source_location_id: int, consume_location_id: int, output_location_id: int, purchase_order_line_id?: int|null, external_unit_cost?: string|null, notes?: string|null}  $data
     */
    public function createSubcontract(User $user, array $data): ProductionOrder
    {
        return DB::transaction(function () use ($user, $data): ProductionOrder {
            $company = Company::current();
            $item = Item::query()->with('baseUom')->where('company_id', $company->id)->find((int) $data['item_id']);

            if ($item === null || $item->status !== RecordStatus::Active) {
                throw new ManufacturingException('Select an active item.', 'item_id');
            }

            $bom = Bom::query()->where('company_id', $company->id)->where('item_id', $item->id)->find((int) $data['bom_id']);

            if ($bom === null || $bom->status !== BomStatus::Active) {
                throw new ManufacturingException("Choose an active BOM of {$item->sku}.", 'bom_id');
            }

            [$qty, $fee] = $this->subcontractQuantities($item, (string) $data['planned_qty'], $data['uom_id'] ?? null, (string) ($data['external_unit_cost'] ?? '0'));
            $source = $this->internal((int) $data['source_location_id'], 'source_location_id');
            $consume = $this->subcontractorLocation((int) $data['consume_location_id']);
            $output = $this->internal((int) $data['output_location_id'], 'output_location_id');
            $poLine = filter_var($data['purchase_order_line_id'] ?? null, FILTER_VALIDATE_INT);

            $order = new ProductionOrder([
                'item_id' => $item->id,
                'bom_id' => $bom->id,
                'planned_qty' => (string) $qty,
                'uom_id' => $item->base_uom_id,
                'source_location_id' => $source->id,
                'output_location_id' => $output->id,
                'wip_location_id' => Location::system(LocationType::Production)->id,
                'consume_location_id' => $consume->id,
                'planned_date' => CarbonImmutable::parse($data['planned_date'])->toDateString(),
                'notes' => isset($data['notes']) && trim((string) $data['notes']) !== '' ? trim((string) $data['notes']) : null,
            ]);
            $order->company_id = $company->id;
            $order->order_type = ProductionOrderType::Subcontract;
            $order->purchase_order_line_id = $poLine === false || $poLine <= 0 ? null : $poLine;
            $order->status = ProductionOrderStatus::Released;
            $order->released_at = now();
            $order->created_by = $user->id;
            $order->number = $this->nextNumber($company->id, CarbonImmutable::today()->year);
            $order->bom_snapshot = $this->subcontractSnapshot($bom, $fee);
            $order->save();

            $requirements = $this->structure->requirements($bom);
            usort($requirements, fn (array $a, array $b): int => $a['item_id'] <=> $b['item_id']);

            foreach ($requirements as $index => $requirement) {
                $component = Item::query()->with('baseUom')->findOrFail($requirement['item_id']);
                $required = $this->round($component, $requirement['qty_per_unit']->multipliedBy($qty));
                $material = new ProductionOrderMaterial([
                    'line_no' => $index + 1,
                    'item_id' => $component->id,
                    // Everything sent is consumed by the receipts; there is no backflush at a subcontractor.
                    'consumption' => Consumption::Manual,
                    'qty_per_unit' => (string) $requirement['qty_per_unit']->toScale(8, RoundingMode::HalfUp),
                    'required_qty' => (string) $required,
                ]);
                $material->production_order_id = $order->id;
                $material->reserved_qty = (string) $this->reservations->reserve($order, $component->id, $source, $required);
                $material->save();
            }

            ActivityLogger::record('production_order.released', $order, "Created subcontract order {$order->number} at {$consume->code} (BOM {$bom->code} v{$bom->version}).", [
                'purchase_order_line_id' => $order->purchase_order_line_id,
            ]);

            return $order->refresh();
        }, attempts: 3);
    }

    /** PO amendment: new quantity (not below the good quantity received) and fee per unit; requirements, reservations and planned cost follow. */
    public function updateSubcontractQty(ProductionOrder $order, User $user, string $plannedQty, string $externalUnitCost): ProductionOrder
    {
        return DB::transaction(function () use ($order, $user, $plannedQty, $externalUnitCost): ProductionOrder {
            $order = $this->lock($order);
            $this->assertSubcontract($order);
            $this->assertSubcontractOpen($order, 'change');
            $qty = BigDecimal::of($this->decimal($plannedQty))->toScale(4, RoundingMode::HalfUp);
            $fee = BigDecimal::of($this->decimal($externalUnitCost));
            // The floor is the good quantity received: scrap the subcontractor lost is not owed again, and an order can only
            // be completed (and closed) once produced ≥ planned, so a PO short-closed after scrap must be able to drop to it.
            $received = BigDecimal::of($order->produced_qty);

            if ($qty->isNegativeOrZero()) {
                throw new ManufacturingException('Enter a quantity greater than zero.', 'planned_qty');
            }

            if ($qty->isLessThan($received)) {
                throw new ManufacturingException("{$order->number} already received {$this->plain($received)} good; the quantity cannot go below that.", 'planned_qty');
            }

            if ($fee->isNegative()) {
                throw new ManufacturingException('The fee per unit cannot be negative.', 'external_unit_cost');
            }

            $snapshot = $order->bom_snapshot ?? [];
            $materialsUnit = BigDecimal::of((string) ($snapshot['materials_unit_cost'] ?? '0'));
            $before = ['planned_qty' => (string) $order->planned_qty, 'external_unit_cost' => (string) ($snapshot['external_unit_cost'] ?? '0')];
            $snapshot['external_unit_cost'] = (string) $fee->toScale(6, RoundingMode::HalfUp);
            $snapshot['planned_unit_cost'] = (string) $materialsUnit->plus($fee)->toScale(6, RoundingMode::HalfUp);
            $order->bom_snapshot = $snapshot;
            $order->planned_qty = (string) $qty;

            foreach ($order->materials()->with('item.baseUom')->get() as $material) {
                if ($material->item !== null && BigDecimal::of($material->qty_per_unit)->isPositive()) {
                    $material->required_qty = (string) $this->round($material->item, BigDecimal::of($material->qty_per_unit)->multipliedBy($qty));
                    $material->save();
                }
            }

            $produced = BigDecimal::of($order->produced_qty);

            if ($produced->isGreaterThanOrEqualTo($qty) && $produced->isPositive()) {
                $order->status = ProductionOrderStatus::Completed;
            } elseif ($order->status === ProductionOrderStatus::Completed) {
                $order->status = ProductionOrderStatus::InProgress;
            }

            $order->save();
            $this->syncSubcontractReservations($order);

            ActivityLogger::record('production_order.updated', $order, "Changed subcontract order {$order->number} to {$this->plain($qty)} at fee {$this->plain($fee)} per unit.", [
                'before' => $before,
                'after' => ['planned_qty' => (string) $qty, 'external_unit_cost' => (string) $fee],
                'by' => $user->id,
            ]);

            return $order->refresh();
        }, attempts: 3);
    }

    /**
     * Send components: posted TR transfer source → consume location, linked to the order, consuming its reservations.
     * Lot items without a lot pick released lots at the source (this order's reserved lots first, then FEFO).
     *
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_id?: int|null, lot_no?: string|null}>  $lines
     */
    public function sendComponents(ProductionOrder $order, User $user, array $lines, CarbonImmutable $date, string $idempotencyKey): StockDocument
    {
        return $this->moveComponents($order, $user, $lines, $date, $idempotencyKey, 'send');
    }

    /**
     * Return components: posted TR transfer consume location → source, linked to the order. Refused beyond what is at
     * the subcontractor for this order.
     *
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_id?: int|null, lot_no?: string|null}>  $lines
     */
    public function returnComponents(ProductionOrder $order, User $user, array $lines, CarbonImmutable $date, string $idempotencyKey): StockDocument
    {
        return $this->moveComponents($order, $user, $lines, $date, $idempotencyKey, 'return');
    }

    /**
     * Write off components lost at the subcontractor: posted scrap (SC) document at the consume location with the
     * reason code (Dr the reason's account or Inventory loss / Cr Inventory), linked to the order. Bypasses the
     * adjustment approval flow: the caller checks permissions.
     *
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_id?: int|null, lot_no?: string|null}>  $lines
     */
    public function writeOffComponents(ProductionOrder $order, User $user, array $lines, int $reasonCodeId, CarbonImmutable $date, string $idempotencyKey): StockDocument
    {
        $key = $this->subcontractKey($idempotencyKey);
        $fingerprint = $this->subcontractFingerprint(['write_off', $lines, $reasonCodeId, $date->toDateString()]);

        return DB::transaction(function () use ($order, $user, $lines, $reasonCodeId, $date, $key, $fingerprint): StockDocument {
            $order = $this->lock($order);

            if (($replay = $this->subcontractReplay($key, $order, 'write_off', $fingerprint)) !== null) {
                return $replay;
            }

            $this->assertSubcontract($order);
            $this->assertSubcontractOpen($order, 'write off components of');
            $reason = ReasonCode::query()->where('company_id', $order->company_id)->where('status', RecordStatus::Active)->find($reasonCodeId)
                ?? throw new ManufacturingException('Choose an active reason code.', 'reason_code_id');
            $requested = $this->componentLines($lines);
            $this->assertAtSubcontractor($order, $requested, false);
            $consume = (int) $order->consume_location_id;
            $docLines = [];

            foreach ($requested as [$item, $qty, $lot]) {
                foreach ($this->componentChunks($order, $item, $qty, $lot, false) as [$lotId, $chunk]) {
                    $docLines[] = ['item_id' => $item->id, 'qty' => (string) $chunk, 'uom_id' => $item->base_uom_id, 'from_location_id' => $consume, 'lot_id' => $lotId];
                }
            }

            $document = $this->documents->createDraft($user, DocumentType::Scrap, [
                'posting_date' => $date->toDateString(),
                'reference' => $order->number,
                'partner_name' => $order->consumeLocation->name ?? null,
                'reason_code_id' => $reason->id,
                'from_location_id' => $consume,
                'notes' => "Components written off at the subcontractor for {$order->number}.",
                'lines' => $docLines,
            ], $order);

            if ($document->doc_type->needsApproval(InventorySetting::current())) {
                // The caller (Purchasing) already checked the user's permission: post through the approval path directly.
                $document->status = DocumentStatus::ForApproval;
                $document->submitted_by = $user->id;
                $document->submitted_at = now();
                $document->save();
                $document = $this->posting->approve($document, $user, $this->innerKey($key, 'write_off'));
            } else {
                $document = $this->posting->post($document, $user, $this->innerKey($key, 'write_off'));
            }

            $this->syncSubcontractReservations($order);
            $this->rememberSubcontractStep($key, $order, 'write_off', $fingerprint, $document, $user);
            ActivityLogger::record('production_order.written_off', $order, "Wrote off components of {$order->number} at the subcontractor ({$document->number}).");

            return $document;
        }, attempts: 3);
    }

    /**
     * Components at the subcontractor for this order: item id → qty (base units, 4 dp, non-zero only), derived from
     * the posted moves of the order's documents at the consume location (sent − returned − used − written off).
     *
     * @return array<int, string>
     */
    public function componentsAtSubcontractor(ProductionOrder $order): array
    {
        $result = [];

        foreach ($this->subcontractBalances($order) as $itemId => $lots) {
            $total = array_reduce($lots, fn (BigDecimal $sum, BigDecimal $qty): BigDecimal => $sum->plus($qty), BigDecimal::zero());

            if (! $total->isZero()) {
                $result[$itemId] = (string) $total->toScale(4);
            }
        }

        ksort($result);

        return $result;
    }

    /**
     * Receive finished goods from the subcontractor, in ONE transaction:
     * 1. production issue at the consume location → WIP (Dr WIP / Cr Inventory at the moving average) for the
     *    materials (BOM × (good + scrap), or the `materials` override in base units);
     * 2. Dr WIP / Cr `fee_credit_account` for `fee_amount`, linked to the order;
     * 3. production output WIP → output location at the planned unit cost (standard cost for standard items), lot
     *    auto-numbered (or `lot_no`) and quarantined per the output rules.
     * Refused when materials exceed what is at the subcontractor for the order, unless negative stock is allowed (non
     * tracked items only). Completes the order when produced ≥ planned. Returns the output document (the issue
     * document when the receipt has no good quantity). These documents cannot be reversed.
     *
     * @param  array{good_qty: string|int|float, scrap_qty?: string|int|float|null, lot_no?: string|null, expiry_date?: string|null, output_location_id?: int|null, materials?: list<array{item_id: int, qty: string}>|null, fee_amount?: string|int|float|null, fee_credit_account?: string|null, date: string|CarbonImmutable, idempotency_key: string}  $data
     */
    public function receiveSubcontract(ProductionOrder $order, User $user, array $data): StockDocument
    {
        $key = $this->subcontractKey((string) $data['idempotency_key']);
        $fingerprintData = $data;
        unset($fingerprintData['idempotency_key']);
        $date = CarbonImmutable::parse($data['date'])->startOfDay();
        $fingerprintData['date'] = $date->toDateString();
        $fingerprint = $this->subcontractFingerprint(['receive', $fingerprintData]);

        return DB::transaction(function () use ($order, $user, $data, $key, $date, $fingerprint): StockDocument {
            $order = $this->lock($order);

            if (($replay = $this->subcontractReplay($key, $order, 'receive', $fingerprint)) !== null) {
                return $replay;
            }

            $this->assertSubcontract($order);
            $this->assertSubcontractOpen($order, 'receive finished goods for');
            $settings = InventorySetting::current();
            $this->posting->assertPostingDate($date, $user, $settings);
            $good = BigDecimal::of($this->decimal($data['good_qty']))->toScale(4, RoundingMode::HalfUp);
            $scrap = BigDecimal::of($this->decimal($data['scrap_qty'] ?? null))->toScale(4, RoundingMode::HalfUp);
            $fee = BigDecimal::of($this->decimal($data['fee_amount'] ?? null))->toScale(4, RoundingMode::HalfUp);
            $feeAccount = trim((string) ($data['fee_credit_account'] ?? ''));

            if ($good->isNegative() || $scrap->isNegative() || $good->plus($scrap)->isZero()) {
                throw new ManufacturingException('Enter a good or scrap quantity greater than zero.', 'good_qty');
            }

            if ($fee->isNegative()) {
                throw new ManufacturingException('The fee cannot be negative.', 'fee_amount');
            }

            if (! $fee->isZero() && ($feeAccount === '' || mb_strlen($feeAccount) > 30)) {
                throw new ManufacturingException('Enter the account to credit for the fee (up to 30 characters).', 'fee_credit_account');
            }

            $item = Item::query()->with('baseUom')->findOrFail($order->item_id);
            $snapshot = $order->bom_snapshot ?? [];
            $unitCost = $this->variances->isStandard($item)
                ? BigDecimal::of((string) $item->standard_cost)->toScale(6, RoundingMode::HalfUp)
                : BigDecimal::of((string) ($snapshot['planned_unit_cost'] ?? '0'))->toScale(6, RoundingMode::HalfUp);
            $outputLocation = isset($data['output_location_id'])
                ? $this->internal((int) $data['output_location_id'], 'output_location_id')
                : Location::query()->findOrFail($order->output_location_id);

            // 1. Issue at the consume location → WIP.
            $consumption = $this->receiptMaterials($order, $good->plus($scrap), $data['materials'] ?? null);
            $this->assertAtSubcontractor($order, array_map(fn (array $row): array => [$row[0]->item, $row[1], null], $consumption), true);
            $issue = null;
            $docLines = [];
            $lineMaterial = [];

            foreach ($consumption as [$material, $qty]) {
                $component = $material->item ?? Item::query()->with('baseUom')->findOrFail($material->item_id);

                foreach ($this->componentChunks($order, $component, $qty, null, false) as [$lotId, $chunk]) {
                    $docLines[] = ['item_id' => $component->id, 'qty' => (string) $chunk, 'uom_id' => $component->base_uom_id, 'from_location_id' => $order->consume_location_id, 'lot_id' => $lotId];
                    $lineMaterial[count($docLines)] = $material;
                }
            }

            if ($docLines !== []) {
                $issue = $this->documents->createDraft($user, DocumentType::ProductionIssue, [
                    'posting_date' => $date->toDateString(),
                    'reference' => $order->number.' subcontract receipt',
                    'partner_name' => $order->consumeLocation->name ?? null,
                    'from_location_id' => $order->consume_location_id,
                    'lines' => $docLines,
                ], $order);
                $issue = $this->posting->post($issue, $user, $this->innerKey($key, 'issue'));
                $values = $this->valuesByMaterial($issue, $lineMaterial);

                foreach ($consumption as [$material, $qty]) {
                    $material->issued_qty = (string) BigDecimal::of($material->issued_qty)->plus($qty)->toScale(4);
                    $material->issued_value = (string) BigDecimal::of($material->issued_value)->plus($values[$material->id] ?? BigDecimal::zero())->toScale(4, RoundingMode::HalfUp);
                    $material->save();
                }
            }

            // 2. Subcontract fee into WIP.
            $feeEntry = null;

            if ($fee->isPositive()) {
                $feeEntry = $this->journal($order, $this->accounts->code($item, AccountRole::Wip), $feeAccount, $fee, "{$order->number} subcontract fee", null, $date);
                $order->external_cost = (string) BigDecimal::of($order->external_cost)->plus($fee)->toScale(4);
            }

            // 3. Output into stock at the planned unit cost (fee included).
            $output = null;
            $mainValue = BigDecimal::zero();
            $lotId = null;
            $lotNo = null;

            if ($good->isPositive()) {
                $sequence = $order->outputs()->count() + 1;
                $given = trim((string) ($data['lot_no'] ?? ''));
                $lotNo = $item->isLotTracked() ? ($given !== '' ? $given : $order->number.'-'.str_pad((string) $sequence, 2, '0', STR_PAD_LEFT)) : null;
                $output = $this->documents->createDraft($user, DocumentType::ProductionOutput, [
                    'posting_date' => $date->toDateString(),
                    'reference' => $order->number,
                    'partner_name' => $order->consumeLocation->name ?? null,
                    'to_location_id' => $outputLocation->id,
                    'lines' => [$this->outputLine($item, $good, $unitCost, $outputLocation, $lotNo, isset($data['expiry_date']) ? (string) $data['expiry_date'] : null)],
                ], $order);
                $output = $this->posting->post($output, $user, $this->innerKey($key, 'output'));
                $this->trace->blockFromComponents($output);

                foreach (StockMove::query()->where('document_id', $output->id)->get() as $move) {
                    $mainValue = $mainValue->plus($move->total_cost);
                    $lotId ??= $move->lot_id;
                }
            }

            $result = $output ?? $issue ?? throw new ManufacturingException('Nothing to post: enter a good quantity or the materials used.', 'good_qty');

            $row = new ProductionOutput([
                'good_qty' => (string) $good,
                'scrap_qty' => (string) $scrap,
                'scrap_kind' => ScrapKind::Normal,
                'lot_id' => $lotId,
                'document_id' => $output?->id,
                // The consumption document of the receipt (production issue at the subcontractor).
                'backflush_document_id' => $issue?->id,
                'unit_cost' => (string) $unitCost,
                'value' => (string) $mainValue->toScale(4, RoundingMode::HalfUp),
                'scrap_value' => '0',
                'posted_by' => $user->id,
                'posted_at' => now(),
            ]);
            $row->production_order_id = $order->id;
            $row->save();

            $order->produced_qty = (string) BigDecimal::of($order->produced_qty)->plus($good)->toScale(4);
            $order->scrapped_qty = (string) BigDecimal::of($order->scrapped_qty)->plus($scrap)->toScale(4);
            $order->output_value = (string) BigDecimal::of($order->output_value)->plus($mainValue)->toScale(4, RoundingMode::HalfUp);
            $order->status = BigDecimal::of($order->produced_qty)->isGreaterThanOrEqualTo($order->planned_qty)
                ? ProductionOrderStatus::Completed
                : ProductionOrderStatus::InProgress;
            $this->refreshMaterialCost($order);
            $order->save();
            $this->syncSubcontractReservations($order);

            $this->rememberSubcontractStep($key, $order, 'receive', $fingerprint, $result, $user, [
                'issue_document_id' => $issue?->id,
                'output_document_id' => $output?->id,
                'fee_entry_id' => $feeEntry?->id,
            ]);
            ActivityLogger::record('production_order.output', $order, "Received {$this->plain($good)} good / {$this->plain($scrap)} scrap from the subcontractor for {$order->number}".($lotNo !== null ? ", lot {$lotNo}" : '').'.', [
                'issue_document_id' => $issue?->id,
                'output_document_id' => $output?->id,
                'fee' => (string) $fee,
            ]);

            return $result;
        }, attempts: 3);
    }

    /**
     * Fee price difference (supplier invoice vs PO fee): Dr WIP / Cr $creditAccount while the order is open, Dr
     * production variance (5185) once it is closed. Negative amounts swap the sides. The frozen date applies.
     */
    public function addExternalCost(ProductionOrder $order, string $amount, string $creditAccount, string $sourceType, int $sourceId, CarbonImmutable $date, User $user, string $idempotencyKey): ExternalCostResult
    {
        $key = $this->subcontractKey($idempotencyKey);
        $creditAccount = trim($creditAccount);
        $value = BigDecimal::of($this->decimal($amount))->toScale(4, RoundingMode::HalfUp);

        if ($value->isZero()) {
            throw new ManufacturingException('Enter an amount other than zero.', 'amount');
        }

        if ($creditAccount === '' || mb_strlen($creditAccount) > 30) {
            throw new StockRuleException('Enter the account to credit (up to 30 characters).', 'credit_account');
        }

        $fingerprint = $this->subcontractFingerprint(['external_cost', $order->id, (string) $value, $creditAccount, $date->toDateString()]);

        return DB::transaction(function () use ($order, $value, $creditAccount, $sourceType, $sourceId, $date, $user, $key, $fingerprint): ExternalCostResult {
            $order = $this->lock($order);
            $request = PostingRequest::query()->where('idempotency_key', $key)->lockForUpdate()->first();

            if ($request !== null) {
                $stored = $request->result ?? [];

                if ($request->action !== PostingAction::ExternalCost || $request->source_type !== $sourceType || $request->source_id !== $sourceId || (int) ($stored['production_order_id'] ?? 0) !== $order->id) {
                    throw new DocumentStateException('This request was already used for another action. Reload the page and try again.', 'idempotency_key');
                }

                if (! hash_equals((string) ($stored['fingerprint'] ?? ''), $fingerprint)) {
                    throw new DocumentStateException('This request key was already used with a different amount, account or date. Reload the page and try again.', 'idempotency_key');
                }

                return ExternalCostResult::fromStored($stored);
            }

            $this->assertSubcontract($order);

            if (in_array($order->status, [ProductionOrderStatus::Draft, ProductionOrderStatus::Cancelled], true)) {
                throw new ManufacturingException("{$order->number} is {$order->status->label()}; no cost can be added.", 'order');
            }

            $this->posting->assertPostingDate($date, $user, InventorySetting::current());
            $item = Item::query()->findOrFail($order->item_id);
            $closed = $order->status === ProductionOrderStatus::Closed;
            $target = $closed ? VarianceAccounts::code(VarianceAccounts::PRODUCTION_VARIANCE) : $this->accounts->code($item, AccountRole::Wip);
            [$debit, $credit] = $value->isPositive() ? [$target, $creditAccount] : [$creditAccount, $target];
            $entry = $this->journal($order, $debit, $credit, $value->abs(), "{$order->number} subcontract fee difference", null, $date, $sourceType, $sourceId);

            if ($closed) {
                $order->variance = (string) BigDecimal::of($order->variance)->plus($value)->toScale(4);
                ProductionOrderVariance::query()->create([
                    'company_id' => $order->company_id,
                    'production_order_id' => $order->id,
                    'cause' => VarianceCause::SubcontractFee,
                    'account' => $target,
                    'amount' => (string) $value,
                    'detail' => 'Fee difference after close',
                ]);
            } else {
                $order->external_cost = (string) BigDecimal::of($order->external_cost)->plus($value)->toScale(4);
            }

            $order->save();
            $result = new ExternalCostResult($order->id, (string) $value, $debit, $credit, $entry?->id, $closed);

            PostingRequest::query()->create([
                'idempotency_key' => $key,
                'stock_document_id' => null,
                'action' => PostingAction::ExternalCost,
                'result_document_id' => null,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'result' => [...$result->toArray(), 'fingerprint' => $fingerprint],
                'user_id' => $user->id,
            ]);

            ActivityLogger::record('production_order.external_cost', $order, "Charged {$this->plain($value)} subcontract fee difference to {$order->number}".($closed ? ' (production variance, order closed)' : '').'.', [
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'credit_account' => $creditAccount,
            ]);

            return $result;
        }, attempts: 3);
    }

    // ----------------------------------------------------------------------------------------- helpers

    /**
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_id?: int|null, lot_no?: string|null}>  $lines
     */
    private function moveComponents(ProductionOrder $order, User $user, array $lines, CarbonImmutable $date, string $idempotencyKey, string $step): StockDocument
    {
        $key = $this->subcontractKey($idempotencyKey);
        $fingerprint = $this->subcontractFingerprint([$step, $lines, $date->toDateString()]);

        return DB::transaction(function () use ($order, $user, $lines, $date, $step, $key, $fingerprint): StockDocument {
            $order = $this->lock($order);

            if (($replay = $this->subcontractReplay($key, $order, $step, $fingerprint)) !== null) {
                return $replay;
            }

            $send = $step === 'send';
            $this->assertSubcontract($order);
            $this->assertSubcontractOpen($order, $send ? 'send components for' : 'return components of');
            $requested = $this->componentLines($lines);

            if (! $send) {
                $this->assertAtSubcontractor($order, $requested, false);
            }

            $consume = (int) $order->consume_location_id;
            [$from, $to] = $send ? [$order->source_location_id, $consume] : [$consume, $order->source_location_id];
            $docLines = [];

            foreach ($requested as [$item, $qty, $lot]) {
                foreach ($this->componentChunks($order, $item, $qty, $lot, $send) as [$lotId, $chunk]) {
                    $docLines[] = ['item_id' => $item->id, 'qty' => (string) $chunk, 'uom_id' => $item->base_uom_id, 'from_location_id' => $from, 'to_location_id' => $to, 'lot_id' => $lotId];
                }
            }

            $document = $this->documents->createDraft($user, DocumentType::Transfer, [
                'posting_date' => $date->toDateString(),
                'reference' => $order->number,
                'partner_name' => $order->consumeLocation->name ?? null,
                'from_location_id' => $from,
                'to_location_id' => $to,
                'notes' => ($send ? 'Components sent to the subcontractor for ' : 'Components returned from the subcontractor for ').$order->number.'.',
                'lines' => $docLines,
            ], $order);
            $document = $this->posting->post($document, $user, $this->innerKey($key, $step));

            if ($send && $order->status === ProductionOrderStatus::Released) {
                $order->status = ProductionOrderStatus::InProgress;
                $order->save();
            }

            $this->syncSubcontractReservations($order);
            $this->rememberSubcontractStep($key, $order, $step, $fingerprint, $document, $user);
            ActivityLogger::record($send ? 'production_order.components_sent' : 'production_order.components_returned', $order, ($send ? 'Sent components of ' : 'Returned components of ')."{$order->number} ({$document->number}).");

            return $document;
        }, attempts: 3);
    }

    /**
     * Snapshot of the BOM for a subcontract order: no operations or by-products; planned unit cost = material roll-up
     * per output unit + the fee per unit.
     *
     * @return array<string, mixed>
     */
    private function subcontractSnapshot(Bom $bom, BigDecimal $fee): array
    {
        $bom->load(['lines.component', 'outputUom']);
        $rollUp = $this->structure->rollUp($bom);
        $outputBase = $rollUp['output_base'];
        $materialsUnit = $outputBase->isZero() ? BigDecimal::zero() : $rollUp['materials']->dividedBy($outputBase, 6, RoundingMode::HalfUp);

        return [
            'bom_id' => $bom->id,
            'code' => $bom->code,
            'version' => $bom->version,
            'output_qty' => (string) $bom->output_qty,
            'output_uom' => $bom->outputUom->symbol ?? '',
            'output_base' => (string) $outputBase,
            'lines' => $bom->lines->map(fn ($line): array => [
                'component_item_id' => $line->component_item_id,
                'sku' => $line->component->sku ?? '',
                'name' => $line->component->name ?? '',
                'qty_base' => (string) $line->qty_base,
                'scrap_pct' => (string) $line->scrap_pct,
                'consumption' => $line->consumption->value,
                'is_phantom' => $line->is_phantom,
            ])->all(),
            'operations' => [],
            'outputs' => [],
            'rollup' => [
                'materials' => (string) $rollUp['materials'],
                'labour' => '0.0000',
                'overhead' => '0.0000',
                'byproducts' => '0.0000',
                'total' => (string) $rollUp['materials'],
            ],
            'materials_unit_cost' => (string) $materialsUnit,
            'external_unit_cost' => (string) $fee->toScale(6, RoundingMode::HalfUp),
            'planned_unit_cost' => (string) $materialsUnit->plus($fee)->toScale(6, RoundingMode::HalfUp),
        ];
    }

    /** @return array{0: BigDecimal, 1: BigDecimal} planned qty in base units (4 dp) and fee per base unit */
    private function subcontractQuantities(Item $item, string $plannedQty, mixed $uomId, string $fee): array
    {
        $entered = BigDecimal::of($this->decimal($plannedQty));
        $perUnit = BigDecimal::of($this->decimal($fee));

        if ($entered->isNegativeOrZero()) {
            throw new ManufacturingException('Enter a quantity greater than zero.', 'planned_qty');
        }

        if ($perUnit->isNegative()) {
            throw new ManufacturingException('The fee per unit cannot be negative.', 'external_unit_cost');
        }

        $uom = $uomId === null || (int) $uomId === $item->base_uom_id ? null : Uom::query()->where('company_id', $item->company_id)->find((int) $uomId);

        if ($uomId !== null && (int) $uomId !== $item->base_uom_id && $uom === null) {
            throw new ManufacturingException('Select a unit of measure.', 'uom_id');
        }

        if ($uom === null) {
            return [$entered->toScale(4, RoundingMode::HalfUp), $perUnit];
        }

        try {
            $base = BigDecimal::of($this->converter->toBase($item, $uom, (string) $entered));
        } catch (UomConversionException $exception) {
            throw new ManufacturingException($exception->getMessage(), 'uom_id');
        }

        // The fee is per ordered unit; the order keeps base units, so the fee per base unit scales by the factor.
        return [$base->toScale(4, RoundingMode::HalfUp), $base->isZero() ? $perUnit : $perUnit->multipliedBy($entered)->dividedBy($base, 6, RoundingMode::HalfUp)];
    }

    private function subcontractorLocation(int $id): Location
    {
        $location = Location::query()
            ->where('company_id', Company::current()->id)
            ->where('type', LocationType::Subcontractor)
            ->where('status', RecordStatus::Active)
            ->find($id);

        return $location ?? throw new ManufacturingException('Choose the subcontractor location the components go to.', 'consume_location_id');
    }

    private function assertSubcontract(ProductionOrder $order): void
    {
        if (! $order->isSubcontract() || $order->consume_location_id === null) {
            throw new ManufacturingException("{$order->number} is not a subcontract order.", 'order');
        }
    }

    private function assertSubcontractOpen(ProductionOrder $order, string $action): void
    {
        if (! $order->status->isRunning()) {
            throw new ManufacturingException("{$order->number} is {$order->status->label()}; you cannot {$action} it.", 'order');
        }
    }

    /**
     * Normalise component lines to base units: [item, qty base, chosen lot or null].
     *
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_id?: int|null, lot_no?: string|null}>  $lines
     * @return list<array{0: Item, 1: BigDecimal, 2: Lot|null}>
     */
    private function componentLines(array $lines): array
    {
        $result = [];
        $companyId = Company::current()->id;

        foreach ($lines as $index => $line) {
            $field = "lines.{$index}";
            $item = Item::query()->with('baseUom')->where('company_id', $companyId)->find((int) $line['item_id'])
                ?? throw new ManufacturingException('Select an item.', "{$field}.item_id");
            $qty = BigDecimal::of($this->decimal($line['qty']));

            if ($qty->isNegativeOrZero()) {
                throw new ManufacturingException('Enter a quantity greater than zero.', "{$field}.qty");
            }

            $uomId = (int) $line['uom_id'];

            if ($uomId !== $item->base_uom_id) {
                $uom = Uom::query()->where('company_id', $companyId)->find($uomId) ?? throw new ManufacturingException('Select a unit of measure.', "{$field}.uom_id");

                try {
                    $qty = BigDecimal::of($this->converter->toBase($item, $uom, (string) $qty));
                } catch (UomConversionException $exception) {
                    throw new ManufacturingException($exception->getMessage(), "{$field}.uom_id");
                }
            }

            $lot = null;

            if ($item->isLotTracked()) {
                $lotId = filter_var($line['lot_id'] ?? null, FILTER_VALIDATE_INT);
                $lotNo = trim((string) ($line['lot_no'] ?? ''));

                if ($lotId !== false && $lotId > 0) {
                    $lot = Lot::query()->where('item_id', $item->id)->find($lotId) ?? throw new ManufacturingException("Select a lot of {$item->sku}.", "{$field}.lot_id");
                } elseif ($lotNo !== '') {
                    $lot = Lot::query()->where('item_id', $item->id)->where('lot_no', $lotNo)->first() ?? throw new ManufacturingException("Lot {$lotNo} of {$item->sku} does not exist.", "{$field}.lot_no");
                }
            }

            $result[] = [$item, $qty->toScale(4, RoundingMode::HalfUp), $lot];
        }

        if ($result === []) {
            throw new ManufacturingException('Add at least one line.', 'lines');
        }

        return $result;
    }

    /**
     * Lot chunks of one component line: the chosen lot; else (lot items) released lots at the source for a send
     * (reserved by this order first, then FEFO), or this order's lots at the consume location (FEFO).
     *
     * @return list<array{0: int|null, 1: BigDecimal}>
     */
    private function componentChunks(ProductionOrder $order, Item $item, BigDecimal $qty, ?Lot $lot, bool $fromSource): array
    {
        if (! $item->isLotTracked() || $lot !== null) {
            return [[$lot?->id, $qty]];
        }

        if ($fromSource) {
            return $this->issueLots($order, $item, $qty);
        }

        $open = $this->subcontractBalances($order)[$item->id] ?? [];
        $lots = Lot::query()->whereIn('id', array_keys($open))->get()->keyBy('id');
        $lotOrder = array_keys($open);
        usort($lotOrder, fn (int $a, int $b): int => [($lots->get($a)?->expiry_date?->format('Y-m-d') ?? '9999-12-31'), $a] <=> [($lots->get($b)?->expiry_date?->format('Y-m-d') ?? '9999-12-31'), $b]);
        $chunks = [];
        $remaining = $qty;

        foreach ($lotOrder as $lotId) {
            $available = $open[$lotId];

            if ($remaining->isNegativeOrZero() || $available->isNegativeOrZero() || $lotId === 0) {
                continue;
            }

            $take = $available->isLessThan($remaining) ? $available : $remaining;
            $chunks[] = [$lotId, $take];
            $remaining = $remaining->minus($take);
        }

        if ($remaining->isPositive()) {
            throw new ManufacturingException("Only {$this->plain($qty->minus($remaining))} of {$item->sku} is at the subcontractor for {$order->number}; {$this->plain($qty)} needed.", 'lines');
        }

        return $chunks;
    }

    /**
     * Net qty per item and lot (lot key 0 = no lot) at the consume location from the posted moves of the order's documents.
     *
     * @return array<int, array<int, BigDecimal>>
     */
    private function subcontractBalances(ProductionOrder $order): array
    {
        if ($order->consume_location_id === null) {
            return [];
        }

        $consume = (int) $order->consume_location_id;
        $rows = DB::table('stock_moves')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_moves.document_id')
            ->where('stock_documents.source_type', $order->getMorphClass())
            ->where('stock_documents.source_id', $order->id)
            ->where(fn ($query) => $query->where('stock_moves.to_location_id', $consume)->orWhere('stock_moves.from_location_id', $consume))
            ->get(['stock_moves.item_id', 'stock_moves.lot_id', 'stock_moves.qty_base', 'stock_moves.to_location_id']);
        $result = [];

        foreach ($rows as $row) {
            $itemId = (int) $row->item_id;
            $lotKey = (int) ($row->lot_id ?? 0);
            $qty = BigDecimal::of((string) $row->qty_base);
            $current = $result[$itemId][$lotKey] ?? BigDecimal::zero();
            $result[$itemId][$lotKey] = (int) $row->to_location_id === $consume ? $current->plus($qty) : $current->minus($qty);
        }

        return $result;
    }

    /**
     * Refuse quantities beyond what is at the subcontractor for the order. A receipt may go below zero only when
     * negative stock is allowed and the item is not lot/serial tracked.
     *
     * @param  list<array{0: Item|null, 1: BigDecimal, 2: Lot|null}>  $requested
     */
    private function assertAtSubcontractor(ProductionOrder $order, array $requested, bool $receipt): void
    {
        $at = $this->componentsAtSubcontractor($order);
        $wanted = [];
        $items = [];

        foreach ($requested as [$item, $qty]) {
            if ($item === null) {
                continue;
            }

            $wanted[$item->id] = ($wanted[$item->id] ?? BigDecimal::zero())->plus($qty);
            $items[$item->id] = $item;
        }

        $negative = $receipt && InventorySetting::current()->enabled(Feature::NegativeStock);

        foreach ($wanted as $itemId => $qty) {
            $available = BigDecimal::of($at[$itemId] ?? '0');

            if ($qty->isGreaterThan($available) && ! ($negative && $items[$itemId]->tracking === Tracking::None)) {
                $item = $items[$itemId];
                $uom = $item->baseUom->symbol ?? '';

                throw new ManufacturingException(
                    "Only {$this->plain($available->isNegative() ? BigDecimal::zero() : $available)} {$uom} of {$item->sku} is at the subcontractor for {$order->number}; {$this->plain($qty)} {$uom} needed.",
                    $receipt ? 'materials' : 'lines',
                );
            }
        }
    }

    /**
     * Materials a receipt consumes: qty per unit × units (BOM incl. scrap %), or the override list {item_id, qty}
     * (base units) which replaces it entirely. Override items that are not materials of the order get a material row.
     *
     * @param  list<array{item_id: int, qty: string}>|null  $override
     * @return list<array{0: ProductionOrderMaterial, 1: BigDecimal}>
     */
    private function receiptMaterials(ProductionOrder $order, BigDecimal $units, ?array $override): array
    {
        $materials = $order->materials()->with('item.baseUom')->get();
        $result = [];

        if ($override === null) {
            foreach ($materials as $material) {
                if ($material->item === null) {
                    continue;
                }

                $qty = $this->round($material->item, BigDecimal::of($material->qty_per_unit)->multipliedBy($units));

                if ($qty->isPositive()) {
                    $result[] = [$material, $qty];
                }
            }

            return $result;
        }

        $byItem = $materials->keyBy('item_id');

        foreach ($override as $index => $line) {
            $qty = BigDecimal::of($this->decimal($line['qty']))->toScale(4, RoundingMode::HalfUp);

            if ($qty->isNegative()) {
                throw new ManufacturingException('Quantities cannot be negative.', "materials.{$index}.qty");
            }

            if ($qty->isZero()) {
                continue;
            }

            $itemId = (int) $line['item_id'];
            $material = $byItem->get($itemId);

            if ($material === null) {
                $item = Item::query()->with('baseUom')->where('company_id', $order->company_id)->find($itemId)
                    ?? throw new ManufacturingException('Select an item.', "materials.{$index}.item_id");
                $material = new ProductionOrderMaterial([
                    'line_no' => (int) $materials->max('line_no') + 1 + $index,
                    'item_id' => $item->id,
                    'consumption' => Consumption::Manual,
                    'qty_per_unit' => '0',
                    'required_qty' => '0',
                ]);
                $material->production_order_id = $order->id;
                $material->save();
                $material->setRelation('item', $item);
                $byItem->put($itemId, $material);
            }

            $result[] = [$material, $qty];
        }

        return $result;
    }

    /**
     * Reservations at the source follow what still has to be sent: required − consumed by receipts − at the subcontractor.
     */
    private function syncSubcontractReservations(ProductionOrder $order): void
    {
        $atSubcontractor = $this->componentsAtSubcontractor($order);
        $open = $this->reservations->openByItem($order);
        $source = Location::query()->findOrFail($order->source_location_id);

        foreach ($order->materials()->orderBy('item_id')->get() as $material) {
            $target = BigDecimal::of($material->required_qty)->minus($material->issued_qty)->minus($atSubcontractor[$material->item_id] ?? '0');
            $target = $target->isNegative() ? BigDecimal::zero() : $target;
            $have = $open[$material->item_id] ?? BigDecimal::zero();

            if ($target->isGreaterThan($have)) {
                $this->reservations->reserve($order, $material->item_id, $source, $target->minus($have));
            } elseif ($target->isLessThan($have)) {
                $this->reservations->reduce($order, $material->item_id, $have->minus($target));
            }
        }

        $this->syncReserved($order);
    }

    private function subcontractKey(string $key): string
    {
        $key = trim($key);

        if ($key === '') {
            throw new DocumentStateException('The request has no idempotency key. Reload the page and try again.', 'idempotency_key');
        }

        return $key;
    }

    /** Key of a document posted inside a subcontract step (the step's own key records the step). */
    private function innerKey(string $key, string $part): string
    {
        return 'sc:'.hash('sha256', $key.'|'.$part);
    }

    private function subcontractFingerprint(mixed $data): string
    {
        return hash('sha256', (string) json_encode($data));
    }

    private function subcontractReplay(string $key, ProductionOrder $order, string $step, string $fingerprint): ?StockDocument
    {
        $request = PostingRequest::query()->where('idempotency_key', $key)->lockForUpdate()->first();

        if ($request === null) {
            return null;
        }

        $stored = $request->result ?? [];

        if ($request->action !== PostingAction::Subcontract || $request->source_type !== $order->getMorphClass()
            || $request->source_id !== $order->id || ($stored['step'] ?? null) !== $step) {
            throw new DocumentStateException('This request was already used for another action. Reload the page and try again.', 'idempotency_key');
        }

        if (! hash_equals((string) ($stored['fingerprint'] ?? ''), $fingerprint)) {
            throw new DocumentStateException('This request key was already used with different quantities or dates. Reload the page and try again.', 'idempotency_key');
        }

        return StockDocument::query()->findOrFail($request->result_document_id);
    }

    /** @param  array<string, mixed>  $extra */
    private function rememberSubcontractStep(string $key, ProductionOrder $order, string $step, string $fingerprint, StockDocument $document, User $user, array $extra = []): void
    {
        PostingRequest::query()->create([
            'idempotency_key' => $key,
            'stock_document_id' => $document->id,
            'action' => PostingAction::Subcontract,
            'result_document_id' => $document->id,
            'source_type' => $order->getMorphClass(),
            'source_id' => $order->id,
            'result' => ['step' => $step, 'fingerprint' => $fingerprint, ...$extra],
            'user_id' => $user->id,
        ]);
    }

    private function hasSubcontractDocuments(ProductionOrder $order): bool
    {
        return StockDocument::query()
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->id)
            ->whereIn('status', [DocumentStatus::Posted, DocumentStatus::InTransit])
            ->exists();
    }

    /** Message helper: "SKU 5 pcs" list of components still at the subcontractor. */
    private function componentsAtSubcontractorText(ProductionOrder $order): string
    {
        $parts = [];
        $items = Item::query()->with('baseUom')->whereIn('id', array_keys($this->componentsAtSubcontractor($order)))->get()->keyBy('id');

        foreach ($this->componentsAtSubcontractor($order) as $itemId => $qty) {
            if (BigDecimal::of($qty)->isPositive()) {
                $item = $items->get($itemId);
                $parts[] = trim(($item->sku ?? "#{$itemId}").' '.Str::of($qty)->rtrim('0')->rtrim('.').' '.($item->baseUom->symbol ?? ''));
            }
        }

        return implode(', ', $parts);
    }
}
