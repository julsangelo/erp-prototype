<?php

namespace App\Purchasing;

use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\ReasonAffects;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\SubcontractorLocations;
use App\Inventory\UomConverter;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\ManufacturingException;
use App\Manufacturing\ProductionOrderService;
use App\Models\Company;
use App\Models\Item;
use App\Models\Location;
use App\Models\PostingRequest;
use App\Models\ProductionOrder;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\StockBalance;
use App\Models\StockDocument;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Subcontracting on the Purchasing side. Manufacturing owns the subcontract production orders and every stock
 * and WIP posting (ProductionOrderService, no permission checks inside); this class decides when to call it:
 *
 * - a supplier flagged as subcontractor gets its subcontractor location (Inventory), un-flagging is refused while
 *   it still has open subcontract lines or stock there;
 * - approval of a purchase order creates one released subcontract production order per subcontract line
 *   (BOM × qty in base units, fee net of VAT × fx per base unit as external cost), an approved amendment
 *   updates it, cancelling the purchase order cancels it (refused once anything was posted on it);
 * - the operations of the purchase order page: send / return components, write off at the subcontractor and
 *   receive finished goods (fee Dr WIP / Cr GRNI; qty_received and scrap_qty on the line follow);
 * - the fee invoice: the price difference of a subcontract line goes from PPV to the order (WIP while open,
 *   production variance once closed), and back when the invoice is voided;
 * - closing the purchase order is refused while components sit at the subcontractor, and closes the orders.
 *
 * Callers check permissions; every posting here takes an idempotency key that is unique per action and submission.
 */
class SubcontractService
{
    /** Purchase order statuses components may be sent in. */
    public const array SENDABLE = [
        PurchaseOrderStatus::Approved,
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
    ];

    /** Statuses components may come back or be written off in: also after everything was received. */
    public const array RETURNABLE = [
        PurchaseOrderStatus::Approved,
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
        PurchaseOrderStatus::Billed,
    ];

    /** Purchase order statuses whose subcontract lines are open (un-flagging the supplier is refused). */
    public const array OPEN = [
        PurchaseOrderStatus::Draft,
        PurchaseOrderStatus::ForApproval,
        PurchaseOrderStatus::Approved,
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
        PurchaseOrderStatus::Billed,
    ];

    public const string INVOICE_SOURCE = 'supplier_invoice';

    /** Reason code kinds a write-off at the subcontractor takes (the panel lists the same). */
    public const array WRITE_OFF_REASONS = [ReasonAffects::Scrap, ReasonAffects::Adjustment];

    public function __construct(
        private readonly ProductionOrderService $orders,
        private readonly SubcontractorLocations $locations,
        private readonly UomConverter $converter,
        private readonly ReceiptPricing $pricing,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    // ------------------------------------------------------------------------------------------------ suppliers

    /** The supplier's subcontractor location, created (idempotently) and remembered on the supplier. */
    public function ensureLocation(Supplier $supplier): Location
    {
        $location = $this->locations->forSupplier($supplier->id, $supplier->code, $supplier->name);

        if ($supplier->subcontract_location_id !== $location->id) {
            $supplier->subcontract_location_id = $location->id;
            $supplier->saveQuietly();
        }

        return $location;
    }

    /** Refuse taking the flag off a supplier that still has open subcontract lines or stock at its location. */
    public function assertCanUnflag(Supplier $supplier): void
    {
        $line = PurchaseOrderLine::query()
            ->where('line_type', LineType::Subcontract->value)
            ->whereHas('order', fn ($query) => $query->where('supplier_id', $supplier->id)->whereIn('status', array_map(fn (PurchaseOrderStatus $status): string => $status->value, self::OPEN)))
            ->with('order:id,number')
            ->orderBy('id')
            ->first();

        if ($line !== null) {
            throw ValidationException::withMessages(['is_subcontractor' => "{$supplier->name} still has open subcontract lines ({$line->order?->number}). Close or cancel them before removing the subcontractor flag."]);
        }

        $locationId = $supplier->subcontract_location_id;

        if ($locationId !== null && StockBalance::query()->where('location_id', $locationId)->where('qty_on_hand', '!=', 0)->exists()) {
            throw ValidationException::withMessages(['is_subcontractor' => "Stock is still at {$supplier->name}'s subcontractor location. Return or write it off before removing the subcontractor flag."]);
        }
    }

    // ------------------------------------------------------------------------------------------------ order lifecycle

    /** Approval (inside the approval transaction): one subcontract production order per subcontract line. */
    public function onApproved(PurchaseOrder $order, User $user): void
    {
        foreach ($this->subcontractLines($order) as $line) {
            if ($line->production_order_id === null) {
                $this->create($order, $line, $user);
            }
        }
    }

    /**
     * Before an approved amendment replaces the lines: the orders of subcontract lines it removes are cancelled,
     * and so are the orders of kept lines whose item, BOM or type changes (afterAmendment then creates a new order
     * when the line is still a subcontract line). Refused, with Manufacturing's reason, once the order cannot be
     * cancelled any more (output received, components still at the subcontractor).
     *
     * @param  list<array{id: int|null, line_type: string, item_id: int|null, bom_id?: int|null}>  $lines  the amended lines
     */
    public function beforeAmendment(PurchaseOrder $order, array $lines, User $user): void
    {
        $proposed = [];

        foreach ($lines as $line) {
            if ($line['id'] !== null) {
                $proposed[$line['id']] = $line;
            }
        }

        foreach ($this->subcontractLines($order) as $line) {
            if ($line->production_order_id === null) {
                continue;
            }

            $next = $proposed[$line->id] ?? null;

            if ($next === null) {
                $this->cancelProductionOrder($order, $line, $user);

                continue;
            }

            if ($next['line_type'] === LineType::Subcontract->value && $next['item_id'] === $line->item_id && ($next['bom_id'] ?? null) === $line->bom_id) {
                continue;
            }

            $production = $this->productionOrder($line);
            $this->cancelProductionOrder($order, $line, $user, 'its item, BOM or type cannot change');
            $line->production_order_id = null;
            $line->save();

            ActivityLogger::record('purchase_order.subcontract_order_replaced', $order, "Cancelled subcontract order {$production->number} of line {$line->line_no}: the amendment changes its item, BOM or type.", [
                'purchase_order_line_id' => $line->id,
                'production_order_id' => $production->id,
            ]);
        }
    }

    /**
     * Why an amendment may not give a subcontract line with an order a new item, BOM or type, or null when it may:
     * the order is replaced, so Manufacturing must still be able to cancel it (no output received, nothing left at
     * the subcontractor).
     */
    public function replacementRefusal(PurchaseOrderLine $line): ?string
    {
        if ($line->production_order_id === null) {
            return null;
        }

        $production = $this->productionOrder($line);

        if ($production->status === ProductionOrderStatus::Cancelled) {
            return null;
        }

        $reason = match (true) {
            ! in_array($production->status, [ProductionOrderStatus::Draft, ProductionOrderStatus::Released, ProductionOrderStatus::InProgress], true) => "{$production->number} is {$production->status->label()}",
            BigDecimal::of($production->produced_qty)->isPositive() || BigDecimal::of($production->scrapped_qty)->isPositive() => "finished goods were already received on {$production->number}",
            ($left = $this->componentsText($this->orders->componentsAtSubcontractor($production))) !== '' => "components are at the subcontractor for {$production->number} ({$left}); return or write them off first",
            default => null,
        };

        return $reason === null ? null : "The item, BOM and type of line {$line->line_no} cannot change: {$reason}. Raise a new line or purchase order instead.";
    }

    /** After an approved amendment: quantities and fees follow the lines; new subcontract lines get their order. */
    public function afterAmendment(PurchaseOrder $order, User $user): void
    {
        foreach ($this->subcontractLines($order) as $line) {
            if ($line->production_order_id === null) {
                $this->create($order, $line, $user);

                continue;
            }

            $production = $this->productionOrder($line);
            [$qty, $fee] = $this->plannedQtyAndFee($order, $line);
            $currentFee = BigDecimal::of((string) ($production->bom_snapshot['external_unit_cost'] ?? '0'));

            if (! $qty->isEqualTo($production->planned_qty) || ! $fee->isEqualTo($currentFee)) {
                $this->orders->updateSubcontractQty($production, $user, (string) $qty, (string) $fee);
            }
        }
    }

    /** Cancelling the purchase order cancels its subcontract orders; refused once anything was posted on one. */
    public function onCancelled(PurchaseOrder $order, User $user): void
    {
        foreach ($this->subcontractLines($order) as $line) {
            if ($line->production_order_id !== null) {
                $this->cancelProductionOrder($order, $line, $user);
            }
        }
    }

    /**
     * Closing the purchase order: refused while components are at the subcontractor; otherwise each subcontract
     * order is closed (leftover WIP to production variance). An order short of its planned qty is first cut down
     * to the good qty received; an order that never received anything and has no postings is cancelled.
     */
    public function onClosed(PurchaseOrder $order, User $user): void
    {
        $this->assertNothingAtSubcontractor($order);

        foreach ($this->subcontractLines($order) as $line) {
            if ($line->production_order_id === null) {
                continue;
            }

            $production = $this->productionOrder($line);

            if (in_array($production->status, [ProductionOrderStatus::Closed, ProductionOrderStatus::Cancelled], true)) {
                continue;
            }

            $produced = BigDecimal::of($production->produced_qty);

            if ($produced->isZero()) {
                // Nothing received and (checked above) nothing left at the subcontractor: cancel the order.
                // Only-scrap receipts cannot be cancelled or completed; that order stays open (documented).
                if (BigDecimal::of($production->scrapped_qty)->isZero()) {
                    $this->orders->cancel($production, $user);
                }

                continue;
            }

            if ($production->status !== ProductionOrderStatus::Completed) {
                $fee = (string) ($production->bom_snapshot['external_unit_cost'] ?? '0');
                $production = $this->orders->updateSubcontractQty($production, $user, (string) $produced, $fee);
            }

            $this->orders->close($production, $user);
        }
    }

    /** Refuse closing while any subcontract order of the purchase order still has components at the subcontractor. */
    public function assertNothingAtSubcontractor(PurchaseOrder $order): void
    {
        foreach ($this->subcontractLines($order) as $line) {
            if ($line->production_order_id === null) {
                continue;
            }

            $production = $this->productionOrder($line);
            $left = $this->componentsText($this->orders->componentsAtSubcontractor($production));

            if ($left !== '') {
                throw new DocumentStateException("Line {$line->line_no}: components are still at the subcontractor for {$production->number} ({$left}). Return or write them off before closing {$order->number}.", 'reason');
            }
        }
    }

    // ------------------------------------------------------------------------------------------------ operations

    /**
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_no?: string|null}>  $lines
     */
    public function sendComponents(PurchaseOrder $order, int $lineId, User $user, array $lines, string $date, string $key): StockDocument
    {
        return $this->move($order, $lineId, $user, $lines, $date, $key, 'send');
    }

    /**
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_no?: string|null}>  $lines
     */
    public function returnComponents(PurchaseOrder $order, int $lineId, User $user, array $lines, string $date, string $key): StockDocument
    {
        return $this->move($order, $lineId, $user, $lines, $date, $key, 'return');
    }

    /**
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_no?: string|null}>  $lines
     */
    public function writeOff(PurchaseOrder $order, int $lineId, User $user, array $lines, int $reasonCodeId, string $date, string $key): StockDocument
    {
        return DB::transaction(function () use ($order, $lineId, $user, $lines, $reasonCodeId, $date, $key): StockDocument {
            [$order, $line, $production, $postKey, $replay] = $this->operable($order, $lineId, self::RETURNABLE, 'write off components of', 'write_off', $key);

            if (! $replay) {
                $this->assertNoSerials($lines);
                $this->assertWriteOffReason($order, $reasonCodeId);
            }

            $document = $this->orders->writeOffComponents($production, $user, $lines, $reasonCodeId, CarbonImmutable::parse($date), $postKey);

            if ($replay) {
                return $document;
            }

            ActivityLogger::record('purchase_order.subcontract_written_off', $order, "Wrote off components at the subcontractor for line {$line->line_no} ({$document->number}).", [
                'purchase_order_line_id' => $line->id,
                'document_id' => $document->id,
            ]);

            return $document;
        }, attempts: 3);
    }

    /**
     * Receive finished goods: good and scrap qty in the purchase order line's unit. Manufacturing issues the
     * materials at the subcontractor, books the fee (good qty × net fee × fx, 2 dp) Dr WIP / Cr GRNI and puts the
     * output into stock; the line's qty_received grows by the good qty and scrap_qty by the scrap. Good qty
     * beyond the over-receipt tolerance is refused (no approval path for subcontract receipts).
     *
     * @param  array{good_qty: string, scrap_qty?: string|null, lot_no?: string|null, expiry_date?: string|null, output_location_id?: int|null, materials?: list<array{item_id: int, qty: string}>|null, date: string}  $data
     */
    public function receive(PurchaseOrder $order, int $lineId, User $user, array $data, string $key): StockDocument
    {
        return DB::transaction(function () use ($order, $lineId, $user, $data, $key): StockDocument {
            // A replay of the same submission returns the earlier document (Manufacturing checks it is the same
            // submission); the line was already updated then. The receipt guards below would refuse retrying a
            // lost final receipt, so they only run for a new submission.
            [$order, $line, $production, $postKey, $replay] = $this->operable($order, $lineId, null, 'receive finished goods for', 'receive', $key);

            if (! $replay) {
                $this->progress->assertReceivable($order, 'good_qty');
            }

            $good = BigDecimal::of($data['good_qty'])->toScale(4, RoundingMode::HalfUp);
            $scrap = BigDecimal::of($data['scrap_qty'] ?? '0')->toScale(4, RoundingMode::HalfUp);

            if ($good->isNegative() || $scrap->isNegative() || $good->plus($scrap)->isZero()) {
                throw ValidationException::withMessages(['good_qty' => 'Enter a good or scrap qty above zero.']);
            }

            if (! $replay) {
                $this->progress->assertWithinTolerance($line, BigDecimal::of($line->qty_received)->plus($good), 'good_qty');
            }

            $item = Item::query()->with('baseUom')->findOrFail($line->item_id);
            $settings = PurchasingSetting::current();
            $fee = $good->multipliedBy($this->pricing->netUnitPrice($order, $line))->toScale(2, RoundingMode::HalfUp);

            $document = $this->orders->receiveSubcontract($production, $user, array_filter([
                'good_qty' => (string) $this->toBase($item, $line, $good, 'good_qty'),
                'scrap_qty' => (string) $this->toBase($item, $line, $scrap, 'scrap_qty'),
                'lot_no' => $data['lot_no'] ?? null,
                'expiry_date' => $data['expiry_date'] ?? null,
                'output_location_id' => $data['output_location_id'] ?? null,
                'materials' => $data['materials'] ?? null,
                'fee_amount' => (string) $fee,
                'fee_credit_account' => $settings->account('grni'),
                'date' => $data['date'],
                'idempotency_key' => $postKey,
            ], fn (mixed $value): bool => $value !== null));

            if ($replay) {
                return $document;
            }

            $before = $order->status;
            $line->qty_received = (string) BigDecimal::of($line->qty_received)->plus($good)->toScale(4);
            $line->scrap_qty = (string) BigDecimal::of($line->scrap_qty)->plus($scrap)->toScale(4);
            $line->save();
            $after = $this->progress->refreshStatus($order) ?? $before;

            ActivityLogger::record('purchase_order.subcontract_received', $order, "Received {$good->strippedOfTrailingZeros()} good / {$scrap->strippedOfTrailingZeros()} scrap {$line->unitLabel()} {$line->description} ({$document->number}).", [
                'purchase_order_line_id' => $line->id,
                'document_id' => $document->id,
                'fee' => (string) $fee,
                'before' => ['status' => $before->value],
                'after' => ['status' => $after->value],
            ]);

            return $document;
        }, attempts: 3);
    }

    // ------------------------------------------------------------------------------------------------ invoices

    /**
     * After a supplier invoice posted (same transaction): the PHP price difference of each subcontract line
     * (invoice net at the invoice rate − GRNI cleared at the PO rate) moves from PPV to the production order.
     *
     * @param  list<array{line_id: int, order_line: PurchaseOrderLine, difference: BigDecimal}>  $differences
     */
    public function invoicePosted(SupplierInvoice $invoice, array $differences, User $user): void
    {
        $ppv = PurchasingSetting::current()->account('ppv');
        $date = CarbonImmutable::parse($invoice->invoice_date->toDateString());

        foreach ($differences as $difference) {
            $orderLine = $difference['order_line'];

            if ($orderLine->line_type !== LineType::Subcontract || $orderLine->production_order_id === null || $difference['difference']->isZero()) {
                continue;
            }

            $this->orders->addExternalCost(
                $this->productionOrder($orderLine),
                (string) $difference['difference'],
                $ppv,
                self::INVOICE_SOURCE,
                $invoice->id,
                $date,
                $user,
                "pur-si:{$invoice->company_id}:{$invoice->id}:{$difference['line_id']}:post",
            );
        }
    }

    /**
     * Voiding a posted invoice gives the fee differences it charged back (same transaction), dated like the
     * invoice's reversal journal.
     */
    public function invoiceVoided(SupplierInvoice $invoice, User $user, CarbonImmutable $date): void
    {
        $ppv = PurchasingSetting::current()->account('ppv');
        $requests = PostingRequest::query()
            ->where('source_type', self::INVOICE_SOURCE)
            ->where('source_id', $invoice->id)
            ->where('idempotency_key', 'like', "pur-si:{$invoice->company_id}:{$invoice->id}:%:post")
            ->orderBy('id')
            ->get();

        foreach ($requests as $request) {
            $stored = $request->result ?? [];
            $amount = BigDecimal::of((string) ($stored['amount'] ?? '0'));
            $production = ProductionOrder::query()->find((int) ($stored['production_order_id'] ?? 0));

            if ($production === null || $amount->isZero()) {
                continue;
            }

            $this->orders->addExternalCost(
                $production,
                (string) $amount->negated(),
                $ppv,
                self::INVOICE_SOURCE,
                $invoice->id,
                $date,
                $user,
                str_replace(':post', ':void', $request->idempotency_key),
            );
        }
    }

    // ------------------------------------------------------------------------------------------------ helpers

    /**
     * Planned qty in the item's base unit (4 dp) and the fee per base unit in pesos (net of VAT × fx, 6 dp).
     *
     * @return array{0: BigDecimal, 1: BigDecimal}
     */
    public function plannedQtyAndFee(PurchaseOrder $order, PurchaseOrderLine $line): array
    {
        $item = Item::query()->with('baseUom')->findOrFail($line->item_id);
        $qty = BigDecimal::of($line->qty_ordered);
        $base = $this->toBase($item, $line, $qty, 'qty');
        $price = $this->pricing->netUnitPrice($order, $line);
        $fee = $base->isZero() ? $price : $price->multipliedBy($qty)->dividedBy($base, 6, RoundingMode::HalfUp);

        return [$base, $fee->toScale(6, RoundingMode::HalfUp)];
    }

    /** Base units per one purchase order line unit. */
    public function factor(Item $item, PurchaseOrderLine $line): BigDecimal
    {
        if ($line->uom_id === null || $line->uom_id === $item->base_uom_id) {
            return BigDecimal::one();
        }

        return $this->converter->factor($item, Uom::query()->findOrFail($line->uom_id));
    }

    /**
     * "SKU 5 pcs, SKU2 1.5 kg" of an item id → base qty map.
     *
     * @param  array<int, string>  $components
     */
    public function componentsText(array $components): string
    {
        if ($components === []) {
            return '';
        }

        $items = Item::query()->with('baseUom')->whereIn('id', array_keys($components))->get()->keyBy('id');
        $parts = [];

        foreach ($components as $itemId => $qty) {
            $item = $items->get($itemId);
            $parts[] = trim(($item->sku ?? "#{$itemId}").' '.BigDecimal::of($qty)->strippedOfTrailingZeros().' '.($item?->baseUom->symbol ?? ''));
        }

        return implode(', ', $parts);
    }

    public function productionOrder(PurchaseOrderLine $line): ProductionOrder
    {
        return ProductionOrder::query()->findOrFail($line->production_order_id);
    }

    /** @return Collection<int, PurchaseOrderLine> */
    private function subcontractLines(PurchaseOrder $order): Collection
    {
        return PurchaseOrderLine::query()
            ->where('purchase_order_id', $order->id)
            ->where('line_type', LineType::Subcontract->value)
            ->orderBy('line_no')
            ->get();
    }

    private function create(PurchaseOrder $order, PurchaseOrderLine $line, User $user): ProductionOrder
    {
        $supplier = Supplier::query()->findOrFail($order->supplier_id);
        $consume = $supplier->subcontract_location_id !== null
            ? Location::query()->where('type', LocationType::Subcontractor)->find($supplier->subcontract_location_id)
            : null;
        $consume ??= $this->ensureLocation($supplier);
        [$qty, $fee] = $this->plannedQtyAndFee($order, $line);
        $source = $line->deliver_to_location_id ?? $order->ship_to_location_id ?? $this->defaultSource();

        $production = $this->orders->createSubcontract($user, [
            'item_id' => (int) $line->item_id,
            'bom_id' => (int) $line->bom_id,
            'planned_qty' => (string) $qty,
            'uom_id' => null,
            'planned_date' => ($line->expected_date ?? $order->expected_date ?? $order->order_date)->toDateString(),
            'source_location_id' => $source,
            'consume_location_id' => $consume->id,
            'output_location_id' => $source,
            'purchase_order_line_id' => $line->id,
            'external_unit_cost' => (string) $fee,
            'notes' => "Subcontract line {$line->line_no} of {$order->number}.",
        ]);

        $line->production_order_id = $production->id;
        $line->save();

        ActivityLogger::record('purchase_order.subcontract_order_created', $order, "Created subcontract order {$production->number} for line {$line->line_no}.", [
            'purchase_order_line_id' => $line->id,
            'production_order_id' => $production->id,
        ]);

        return $production;
    }

    private function cancelProductionOrder(PurchaseOrder $order, PurchaseOrderLine $line, User $user, ?string $context = null): void
    {
        $production = $this->productionOrder($line);

        if ($production->status === ProductionOrderStatus::Cancelled) {
            return;
        }

        // Manufacturing cancels an order with no output and nothing left at the subcontractor (any fee already
        // booked to WIP goes to variance); otherwise it refuses and says why.
        try {
            $this->orders->cancel($production, $user);
        } catch (ManufacturingException $exception) {
            $context = $context === null ? '' : " {$context}";

            throw new DocumentStateException("Line {$line->line_no} of {$order->number}{$context}: {$exception->getMessage()}", 'reason');
        }
    }

    /** Where components leave from when neither the line nor the order names a location: the main stock location. */
    private function defaultSource(): int
    {
        $locations = Location::query()
            ->where('company_id', Company::current()->id)
            ->where('type', LocationType::Internal)
            ->where('status', RecordStatus::Active)
            ->where('is_quarantine', false)
            ->orderBy('id')
            ->get();
        $location = $locations->first(fn (Location $location): bool => str_ends_with($location->code, '/STOCK')) ?? $locations->first();

        return $location->id ?? throw new StockRuleException('Set up a warehouse location to send components from.', 'reason');
    }

    /**
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_no?: string|null}>  $lines
     */
    private function move(PurchaseOrder $order, int $lineId, User $user, array $lines, string $date, string $key, string $step): StockDocument
    {
        return DB::transaction(function () use ($order, $lineId, $user, $lines, $date, $key, $step): StockDocument {
            $send = $step === 'send';
            [$order, $line, $production, $postKey, $replay] = $this->operable($order, $lineId, $send ? self::SENDABLE : self::RETURNABLE, $send ? 'send components for' : 'return components of', $step, $key);

            if (! $replay) {
                $this->assertNoSerials($lines);
            }

            $day = CarbonImmutable::parse($date);
            $document = $send
                ? $this->orders->sendComponents($production, $user, $lines, $day, $postKey)
                : $this->orders->returnComponents($production, $user, $lines, $day, $postKey);

            if ($replay) {
                return $document;
            }

            ActivityLogger::record($send ? 'purchase_order.subcontract_sent' : 'purchase_order.subcontract_returned', $order, ($send ? 'Sent components to the subcontractor' : 'Returned components from the subcontractor')." for line {$line->line_no} ({$document->number}).", [
                'purchase_order_line_id' => $line->id,
                'document_id' => $document->id,
            ]);

            return $document;
        }, attempts: 3);
    }

    /**
     * Lock the purchase order and line, build the step's idempotency key and check the order may be operated on.
     * A replay (the key was already posted) skips the status check: the earlier submission passed it, and
     * retrying a lost response must return its document even when that step changed the status.
     *
     * @param  list<PurchaseOrderStatus>|null  $statuses  null: the receipt rules decide
     * @return array{0: PurchaseOrder, 1: PurchaseOrderLine, 2: ProductionOrder, 3: string, 4: bool} order, line, production order, posting key, replay
     */
    private function operable(PurchaseOrder $order, int $lineId, ?array $statuses, string $action, string $step, string $submission): array
    {
        $order = PurchaseOrder::query()->with('supplier')->whereKey($order->id)->lockForUpdate()->firstOrFail();
        $line = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->whereKey($lineId)->lockForUpdate()->first();

        if ($line === null || $line->line_type !== LineType::Subcontract) {
            throw new DocumentStateException('Choose a subcontract line of this purchase order.', 'purchase_order_line_id');
        }

        $postKey = self::key($step, $order->company_id, $line->id, $submission);
        $replay = $line->production_order_id !== null && PostingRequest::query()->where('idempotency_key', $postKey)->exists();

        if (! $replay && $statuses !== null && ! in_array($order->status, $statuses, true)) {
            throw new DocumentStateException("Purchase order {$order->number} is {$order->status->label()}; you cannot {$action} it.", 'purchase_order_line_id');
        }

        if ($line->production_order_id === null) {
            throw new DocumentStateException("Line {$line->line_no} has no subcontract order yet; it is created when the purchase order is approved.", 'purchase_order_line_id');
        }

        return [$order, $line, $this->productionOrder($line), $postKey, $replay];
    }

    /** Write-offs take the reason codes the subcontract panel offers: active scrap or adjustment reasons. */
    private function assertWriteOffReason(PurchaseOrder $order, int $reasonCodeId): void
    {
        $allowed = ReasonCode::query()
            ->where('company_id', $order->company_id)
            ->where('status', RecordStatus::Active)
            ->whereIn('affects', array_map(fn (ReasonAffects $affects): string => $affects->value, self::WRITE_OFF_REASONS))
            ->whereKey($reasonCodeId)
            ->exists();

        if (! $allowed) {
            throw ValidationException::withMessages(['reason_code_id' => 'Choose an active scrap or adjustment reason code.']);
        }
    }

    /**
     * Serial-tracked components cannot travel to a subcontractor yet (lots only).
     *
     * @param  list<array{item_id: int, qty: string, uom_id: int, lot_no?: string|null}>  $lines
     */
    private function assertNoSerials(array $lines): void
    {
        $ids = array_map(fn (array $line): int => (int) $line['item_id'], $lines);
        $serial = Item::query()->whereIn('id', $ids)->get()->first(fn (Item $item): bool => $item->isSerialTracked());

        if ($serial !== null) {
            $index = (int) array_search($serial->id, $ids, true);

            throw ValidationException::withMessages(["lines.{$index}.item_id" => "{$serial->sku} is serial-tracked; serial-tracked components cannot be sent to a subcontractor yet."]);
        }
    }

    /**
     * Idempotency key of one action on one line for one submission. posting_requests keys are global and at most
     * 100 characters, so the key names the company and takes the client's UUID only:
     * "pur-sc:{company}:{action}:{line}:{uuid}" is at most 7 + 20 + 1 + 9 + 1 + 20 + 1 + 36 = 95 characters.
     */
    public static function key(string $action, int $companyId, int $lineId, string $submission): string
    {
        $submission = trim($submission);

        if (! Str::isUuid($submission)) {
            throw new DocumentStateException('The request has no valid idempotency key. Reload the page and try again.', 'idempotency_key');
        }

        return "pur-sc:{$companyId}:{$action}:{$lineId}:".strtolower($submission);
    }

    private function toBase(Item $item, PurchaseOrderLine $line, BigDecimal $qty, string $field): BigDecimal
    {
        if ($line->uom_id === null || $line->uom_id === $item->base_uom_id || $qty->isZero()) {
            return $qty->toScale(4, RoundingMode::HalfUp);
        }

        try {
            return BigDecimal::of($this->converter->toBase($item, Uom::query()->findOrFail($line->uom_id), (string) $qty))->toScale(4, RoundingMode::HalfUp);
        } catch (UomConversionException $exception) {
            throw $exception->forField($field);
        }
    }
}
