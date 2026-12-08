<?php

namespace App\Purchasing;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\InventoryException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\PostingService;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\PurchasingSetting;
use App\Models\ServiceAcceptance;
use App\Models\StockDocument;
use App\Models\SupplierInvoice;
use App\Models\Uom;
use App\Models\User;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Receiving against a purchase order: goods receipts (Inventory GR documents) for stock lines,
 * delivery confirmations for non-stock and asset lines, acceptances for service lines, and closing.
 *
 * @phpstan-type ReceiptLine array{row: int, purchase_order_line_id: int, qty: string, uom_id: int, to_location_id: int, lot_no?: string|null, expiry_date?: string|null, serial_no?: string|null}
 * @phpstan-type ReceiptInput array{posting_date: string, notes?: string|null, lines: list<ReceiptLine>}
 */
class ReceivingService
{
    /** Statuses a purchase order can be closed from. */
    public const array CLOSABLE = [
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
        PurchaseOrderStatus::Billed,
    ];

    public function __construct(
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
        private readonly ReceiptPricing $pricing,
        private readonly PurchaseOrderProgress $progress,
        private readonly PurchaseJournal $journal,
        private readonly ReceiptApprovalService $receiptApprovals,
        private readonly AgreementCallOffs $callOffs,
    ) {}

    /**
     * Create a goods receipt draft for stock lines of the order (lines carry the PO price and link) and,
     * with an idempotency key, post it in the same transaction. A draft that takes a line beyond the over-receipt
     * tolerance is not posted: an over-receipt approval is requested for it and the draft is returned as it is. Errors on `lines.N.*` are reported on the
     * caller's row numbers.
     *
     * @param  ReceiptInput  $data
     */
    public function receiveGoods(PurchaseOrder $order, User $user, array $data, ?string $postKey = null): StockDocument
    {
        $rows = array_map(fn (array $line): int => $line['row'], $data['lines']);

        try {
            return DB::transaction(function () use ($order, $user, $data, $postKey): StockDocument {
                $order = $this->lockOrder($order);
                $settings = PurchasingSetting::current();

                if (! $settings->enabled(PurchasingFeature::StockLines)) {
                    throw new DocumentStateException('Stock lines are switched off in the purchasing settings.');
                }

                $this->progress->assertReceivable($order);

                if ($order->is_dropship) {
                    throw new DocumentStateException("{$order->number} is a drop-ship order: the supplier delivers to the customer. Use Confirm delivery instead of receiving goods.");
                }

                if ($data['lines'] === []) {
                    throw new StockRuleException('Enter a received qty on at least one line.', 'lines');
                }

                $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get()->keyBy('id');
                $lines = [];

                foreach ($data['lines'] as $index => $input) {
                    $orderLine = $orderLines->get($input['purchase_order_line_id']);

                    if ($orderLine === null || $orderLine->line_type !== LineType::Stock || $orderLine->item_id === null) {
                        throw new StockRuleException('Choose a stock line of this purchase order.', "lines.{$index}.purchase_order_line_id");
                    }

                    $item = Item::query()->with('baseUom')->findOrFail($orderLine->item_id);
                    $uom = Uom::query()->where('company_id', $order->company_id)->find($input['uom_id'])
                        ?? throw new StockRuleException('Select a unit of measure.', "lines.{$index}.uom_id");

                    try {
                        $unitCost = $this->pricing->unitCostIn($order, $orderLine, $item, $uom);
                    } catch (UomConversionException $exception) {
                        throw $exception->forField("lines.{$index}.uom_id");
                    }

                    $lines[] = [
                        'item_id' => $item->id,
                        'qty' => $input['qty'],
                        'uom_id' => $uom->id,
                        'to_location_id' => $input['to_location_id'],
                        'lot_no' => $input['lot_no'] ?? null,
                        'expiry_date' => $input['expiry_date'] ?? null,
                        'serial_no' => $input['serial_no'] ?? null,
                        'unit_cost' => $unitCost,
                        'purchase_order_line_id' => $orderLine->id,
                    ];
                }

                $document = $this->documents->createDraft($user, DocumentType::Receipt, [
                    'posting_date' => $data['posting_date'],
                    'reference' => $order->number,
                    'partner_name' => $order->supplier?->name,
                    'notes' => $data['notes'] ?? null,
                    'lines' => $lines,
                ], $order);

                ActivityLogger::record('purchase_order.receipt_created', $order, "Created goods receipt {$document->number}.", [
                    'document_id' => $document->id,
                    'document_number' => $document->number,
                ]);

                // Beyond the tolerance the draft waits for an over-receipt approval instead of posting.
                if ($this->receiptApprovals->requestIfNeeded($document, $order, $user) !== null) {
                    return $document->refresh();
                }

                if ($postKey !== null) {
                    $document = $this->posting->post($document->refresh(), $user, $postKey);
                }

                return $document;
            }, attempts: 3);
        } catch (InventoryException $exception) {
            if (preg_match('/^lines\.(\d+)\.(.+)$/', $exception->field(), $match) === 1 && isset($rows[(int) $match[1]])) {
                $exception->forField("lines.{$rows[(int) $match[1]]}.{$match[2]}");
            }

            throw $exception;
        }
    }

    /**
     * Confirm delivery of a non-stock or asset line: no stock move; Dr expense (non-stock) or asset
     * clearing (asset) / Cr GRNI at qty × net PO price × fx.
     */
    public function confirmDelivery(PurchaseOrder $order, int $lineId, User $user, string $qty, string $date, ?string $note): PurchaseReceipt
    {
        return DB::transaction(function () use ($order, $lineId, $user, $qty, $date, $note): PurchaseReceipt {
            $order = $this->lockOrder($order);
            $this->progress->assertReceivable($order);
            $line = $this->lockLine($order, $lineId);

            if (! in_array($line->line_type, [LineType::NonStock, LineType::Asset], true)) {
                throw new DocumentStateException('Confirm delivery is for non-stock and asset lines.', 'purchase_order_line_id');
            }

            $amount = BigDecimal::of($qty);

            if (! $amount->isPositive()) {
                throw ValidationException::withMessages(['qty' => 'Enter a qty above zero.']);
            }

            $received = BigDecimal::of($line->qty_received)->plus($amount);
            $this->progress->assertWithinTolerance($line, $received, 'qty');

            $receipt = new PurchaseReceipt([
                'purchase_order_line_id' => $line->id,
                'qty' => (string) $amount,
                'received_at' => $date,
                'received_by' => $user->id,
                'note' => $this->text($note),
            ]);
            $receipt->company_id = $order->company_id;
            $receipt->save();

            $line->qty_received = (string) $received->toScale(4);
            $line->save();

            $settings = PurchasingSetting::current();
            $debit = $line->line_type === LineType::Asset ? $settings->account('asset_clearing') : $this->expenseAccount($line);
            $this->journal->record($receipt, $date, $debit, $settings->account('grni'), $this->pricing->value($order, $line, $amount), "Delivery of {$line->description} on {$order->number}");

            $this->logProgress($order, 'purchase_order.delivery_confirmed', "Confirmed delivery of {$amount->strippedOfTrailingZeros()} {$line->unitLabel()} {$line->description}.", [
                'purchase_order_line_id' => $line->id,
                'qty' => (string) $amount,
            ]);

            return $receipt;
        }, attempts: 3);
    }

    /**
     * Accept a service line up to $pctDone percent (cumulative). qty_received follows the accepted share;
     * the increment is journalled Dr expense / Cr GRNI.
     */
    public function acceptService(PurchaseOrder $order, int $lineId, User $user, string $pctDone, string $date, ?string $note): ServiceAcceptance
    {
        return DB::transaction(function () use ($order, $lineId, $user, $pctDone, $date, $note): ServiceAcceptance {
            $order = $this->lockOrder($order);
            $this->progress->assertReceivable($order);
            $line = $this->lockLine($order, $lineId);

            if ($line->line_type !== LineType::Service) {
                throw new DocumentStateException('Accept service is for service lines.', 'purchase_order_line_id');
            }

            $previous = BigDecimal::of((string) (ServiceAcceptance::query()->where('purchase_order_line_id', $line->id)->max('cumulative_pct') ?? '0'));
            $cumulative = BigDecimal::of($pctDone);

            if ($cumulative->isGreaterThan(100)) {
                throw ValidationException::withMessages(['pct' => 'A service cannot be accepted beyond 100%.']);
            }

            if ($cumulative->isLessThanOrEqualTo($previous)) {
                throw ValidationException::withMessages(['pct' => "Enter more than the {$previous->strippedOfTrailingZeros()}% already accepted."]);
            }

            $before = BigDecimal::of($line->qty_received);
            $received = BigDecimal::of($line->qty_ordered)->multipliedBy($cumulative)->dividedBy(100, 4, RoundingMode::HalfUp);

            $acceptance = new ServiceAcceptance([
                'purchase_order_line_id' => $line->id,
                'pct_accepted' => (string) $cumulative->minus($previous),
                'cumulative_pct' => (string) $cumulative,
                'accepted_by' => $user->id,
                'accepted_at' => $date,
                'note' => $this->text($note),
            ]);
            $acceptance->company_id = $order->company_id;
            $acceptance->save();

            $line->qty_received = (string) $received;
            $line->save();

            $settings = PurchasingSetting::current();
            $this->journal->record($acceptance, $date, $this->expenseAccount($line), $settings->account('grni'), $this->pricing->value($order, $line, $received->minus($before)), "Acceptance of {$line->description} ({$cumulative->strippedOfTrailingZeros()}%) on {$order->number}");

            $this->logProgress($order, 'purchase_order.service_accepted', "Accepted {$line->description} to {$cumulative->strippedOfTrailingZeros()}%.", [
                'purchase_order_line_id' => $line->id,
                'cumulative_pct' => (string) $cumulative,
            ]);

            return $acceptance;
        }, attempts: 3);
    }

    /** Close an order: the remaining qty is no longer expected. */
    public function close(PurchaseOrder $order, User $user, string $reason): PurchaseOrder
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for closing.']);
        }

        return DB::transaction(function () use ($order, $user, $reason): PurchaseOrder {
            $order = $this->lockOrder($order);

            if (! in_array($order->status, self::CLOSABLE, true)) {
                throw new DocumentStateException("A {$order->status->label()} purchase order cannot be closed.");
            }

            if ($order->pending_revision !== null) {
                throw new DocumentStateException("Amendment Rev {$order->pending_revision} is waiting for approval; finish it before closing the order.");
            }

            $pending = SupplierInvoice::query()
                ->whereIn('status', [SupplierInvoiceStatus::Draft->value, SupplierInvoiceStatus::Matched->value, SupplierInvoiceStatus::Exception->value, SupplierInvoiceStatus::OnHold->value])
                ->whereHas('lines', fn ($query) => $query->whereIn('purchase_order_line_id', $order->lines()->select('id')))
                ->orderBy('id')
                ->first();

            if ($pending !== null) {
                throw new DocumentStateException("Supplier invoice {$pending->number} is not posted yet; post or cancel it before closing {$order->number}.");
            }

            $before = $order->status;
            app(SubcontractService::class)->onClosed($order, $user);
            $this->callOffs->onClosed($order);
            $order->status = PurchaseOrderStatus::Closed;
            $order->closed_at = now();
            $order->closed_by = $user->id;
            $order->close_reason = $reason;
            $order->updated_by = $user->id;
            $order->save();

            ActivityLogger::record('purchase_order.closed', $order, "Closed purchase order {$order->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => PurchaseOrderStatus::Closed->value],
                'reason' => $reason,
            ]);

            return $order;
        }, attempts: 3);
    }

    /**
     * Journal account of a non-stock or service line: the leading code of its free-text expense account
     * ("6150 Factory supplies" → "6150").
     */
    public function expenseAccount(PurchaseOrderLine $line): string
    {
        $code = trim(explode(' ', trim((string) $line->expense_account))[0]);

        if ($code === '') {
            throw new DocumentStateException("Line {$line->line_no} has no expense account.", 'purchase_order_line_id');
        }

        return mb_substr($code, 0, 32);
    }

    /** @param  array<string, mixed>  $properties */
    private function logProgress(PurchaseOrder $order, string $event, string $description, array $properties): void
    {
        $before = $order->status;
        $after = $this->progress->refreshStatus($order) ?? $before;

        ActivityLogger::record($event, $order, $description, [
            ...$properties,
            'before' => ['status' => $before->value],
            'after' => ['status' => $after->value],
        ]);
    }

    private function lockOrder(PurchaseOrder $order): PurchaseOrder
    {
        return PurchaseOrder::query()->with('supplier')->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    private function lockLine(PurchaseOrder $order, int $lineId): PurchaseOrderLine
    {
        return PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->whereKey($lineId)->lockForUpdate()->first()
            ?? throw new DocumentStateException('Choose a line of this purchase order.', 'purchase_order_line_id');
    }

    private function text(?string $value): ?string
    {
        $value = $value === null ? null : trim($value);

        return $value === '' ? null : $value;
    }
}
