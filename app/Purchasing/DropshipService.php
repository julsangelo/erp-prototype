<?php

namespace App\Purchasing;

use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\Exceptions\InventoryException;
use App\Inventory\Exceptions\PostingDateException;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Exceptions\UomConversionException;
use App\Inventory\PostingService;
use App\Models\DropshipConfirmation;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\StockDocumentLine;
use App\Models\Uom;
use App\Models\User;
use App\Models\VendorReturnLine;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Drop-ship deliveries: the supplier delivers a drop-ship order straight to the customer.
 *
 * "Confirm delivery" creates and posts an Inventory DS document (Supplier → Customer, Dr drop-ship clearing /
 * Cr GRNI at the PO net price × fx) and records the confirmation (received by, supplier DR, photo) in one
 * transaction. Inventory's StockDocumentPosted event then raises the PO lines' received qty through
 * ReceiptPostingHandler, with the receipt tolerance and status rules. The idempotency key makes a double submit
 * return the first confirmation.
 *
 * "Mark billed" only flags a confirmation once the customer was invoiced: accounting clears the cost to COGS by a
 * manual journal (no Sales module yet). The person who confirmed the delivery cannot mark it billed.
 *
 * @phpstan-type ConfirmLine array{row: int, purchase_order_line_id: int, qty: string, lot_no?: string|null}
 * @phpstan-type ConfirmInput array{delivered_on: string, received_by_name: string, supplier_dr_no: string, lines: list<ConfirmLine>}
 */
class DropshipService
{
    /** Private disk of the proof-of-delivery photos. */
    public const string DISK = 'local';

    public function __construct(
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
        private readonly ReceiptPricing $pricing,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    public function enabled(): bool
    {
        return PurchasingSetting::current()->enabled(PurchasingFeature::Dropship);
    }

    /**
     * Stock lines of the order with qty still open (ordered − received > 0).
     *
     * @return list<PurchaseOrderLine>
     */
    public function openLines(PurchaseOrder $order): array
    {
        return array_values(PurchaseOrderLine::query()
            ->with(['uom:id,symbol', 'item'])
            ->where('purchase_order_id', $order->id)
            ->where('line_type', LineType::Stock)
            ->whereNotNull('item_id')
            ->whereColumn('qty_received', '<', 'qty_ordered')
            ->orderBy('line_no')
            ->get()
            ->all());
    }

    /** Why Confirm delivery cannot be used on this order now, or null when it can. */
    public function refusal(PurchaseOrder $order): ?string
    {
        if (! $order->is_dropship) {
            return "{$order->number} is not a drop-ship order; receive its goods with Receive goods.";
        }

        if (! $this->progress->isReceivable($order)) {
            return "A {$order->status->label()} purchase order cannot take deliveries.";
        }

        if ($this->openLines($order) === []) {
            return 'Every line of this order is fully delivered.';
        }

        return null;
    }

    /**
     * Confirm a supplier delivery to the customer. Errors on `lines.N.*` are reported on the caller's row numbers.
     *
     * @param  ConfirmInput  $data
     */
    public function confirm(PurchaseOrder $order, User $user, array $data, ?UploadedFile $photo, string $idempotencyKey): DropshipConfirmation
    {
        $rows = array_map(fn (array $line): int => $line['row'], $data['lines']);
        $stored = null;
        $idempotencyKey = strtolower(trim($idempotencyKey));

        if (! Str::isUuid($idempotencyKey)) {
            throw new DocumentStateException('The request has no valid idempotency key. Reload the page and try again.', 'idempotency_key');
        }

        try {
            return DB::transaction(function () use ($order, $user, $data, $photo, $idempotencyKey, &$stored): DropshipConfirmation {
                // A retried attempt (deadlock) stores the photo again.
                if (is_string($stored)) {
                    Storage::disk(self::DISK)->delete($stored);
                    $stored = null;
                }

                $order = PurchaseOrder::query()->with('supplier')->whereKey($order->id)->lockForUpdate()->firstOrFail();

                // The order lock serialises submits, so a replay always sees the first one's confirmation.
                $earlier = DropshipConfirmation::query()
                    ->where('company_id', $order->company_id)
                    ->where('idempotency_key', $idempotencyKey)
                    ->first();

                if ($earlier !== null) {
                    if ($earlier->purchase_order_id !== $order->id) {
                        throw new DocumentStateException('This form was already used for another order. Reload the page and try again.');
                    }

                    return $earlier;
                }

                if (! $order->is_dropship) {
                    throw new DocumentStateException("{$order->number} is not a drop-ship order; receive its goods with Receive goods.");
                }

                $this->progress->assertReceivable($order);

                if ($data['lines'] === []) {
                    throw new StockRuleException('Enter a delivered qty on at least one line.', 'lines');
                }

                try {
                    $this->posting->assertPostingDate(CarbonImmutable::parse($data['delivered_on'])->startOfDay(), $user, InventorySetting::current());
                } catch (PostingDateException $exception) {
                    throw $exception->forField('delivered_on');
                }

                $lines = $this->documentLines($order, $data['lines']);

                $document = $this->documents->createDraft($user, DocumentType::Dropship, [
                    'posting_date' => $data['delivered_on'],
                    'direction' => 'delivery',
                    'reference' => $order->number,
                    'partner_name' => $order->dropship_customer_name,
                    'notes' => "Supplier DR {$data['supplier_dr_no']}, received by {$data['received_by_name']}",
                    'lines' => $lines,
                ], $order);
                $document = $this->posting->post($document->refresh(), $user, self::postingKey($order->company_id, $idempotencyKey));

                if ($photo !== null) {
                    $stored = $photo->store("dropship/{$order->company_id}", self::DISK);

                    if ($stored === false) {
                        throw new DocumentStateException('The photo could not be saved. Try again.', 'photo');
                    }
                }

                $confirmation = new DropshipConfirmation([
                    'delivered_on' => $data['delivered_on'],
                    'received_by_name' => $data['received_by_name'],
                    'supplier_dr_no' => $data['supplier_dr_no'],
                ]);
                $confirmation->company_id = $order->company_id;
                $confirmation->purchase_order_id = $order->id;
                $confirmation->stock_document_id = $document->id;
                $confirmation->attachment_path = is_string($stored) ? $stored : null;
                $confirmation->idempotency_key = $idempotencyKey;
                $confirmation->created_by = $user->id;
                $confirmation->save();

                ActivityLogger::record('purchase_order.dropship_confirmed', $order, "Confirmed the supplier's delivery to {$order->dropship_customer_name} with {$document->number} (supplier DR {$confirmation->supplier_dr_no}).", [
                    'dropship_confirmation_id' => $confirmation->id,
                    'document_id' => $document->id,
                    'document_number' => $document->number,
                ]);

                return $confirmation;
            }, attempts: 3);
        } catch (Throwable $exception) {
            if (is_string($stored)) {
                Storage::disk(self::DISK)->delete($stored);
            }

            if ($exception instanceof InventoryException && preg_match('/^lines\.(\d+)\.(.+)$/', $exception->field(), $match) === 1 && isset($rows[(int) $match[1]])) {
                $exception->forField("lines.{$rows[(int) $match[1]]}.{$match[2]}");
            }

            throw $exception;
        }
    }

    /**
     * Mark a posted delivery as billed to the customer. Accounting posts Dr COGS / Cr drop-ship clearing itself.
     */
    public function markBilled(DropshipConfirmation $confirmation, User $user, string $reference): DropshipConfirmation
    {
        $reference = trim($reference);

        if ($reference === '') {
            throw ValidationException::withMessages(['billed_reference' => 'Enter the customer invoice or billing reference.']);
        }

        return DB::transaction(function () use ($confirmation, $user, $reference): DropshipConfirmation {
            $confirmation = DropshipConfirmation::query()->with(['order', 'document'])->whereKey($confirmation->id)->lockForUpdate()->firstOrFail();
            $number = $confirmation->document->number ?? 'this delivery';

            if ($confirmation->billed_at !== null) {
                throw new DocumentStateException("{$number} is already marked billed ({$confirmation->billed_reference}).");
            }

            if ($confirmation->document === null || $confirmation->document->reversed_by_id !== null) {
                throw new DocumentStateException("{$number} was reversed; there is nothing to bill.");
            }

            $clearing = $this->clearing(StockDocumentLine::query()->where('document_id', $confirmation->stock_document_id)->get());

            if (! $clearing['delivered']->minus($clearing['returned'])->isPositive()) {
                throw new DocumentStateException("Everything delivered with {$number} came back from the customer and went back to the supplier; there is nothing to bill.");
            }

            if ($confirmation->created_by === $user->id) {
                throw new DocumentStateException('You confirmed this delivery, so someone else must mark it billed.');
            }

            $confirmation->billed_at = now();
            $confirmation->billed_by = $user->id;
            $confirmation->billed_reference = mb_substr($reference, 0, 100);
            $confirmation->save();

            if ($confirmation->order !== null) {
                ActivityLogger::record('purchase_order.dropship_billed', $confirmation->order, "Marked drop-ship delivery {$number} billed to the customer ({$confirmation->billed_reference}).", [
                    'dropship_confirmation_id' => $confirmation->id,
                    'document_id' => $confirmation->stock_document_id,
                    'billed_reference' => $confirmation->billed_reference,
                ]);
            }

            return $confirmation;
        }, attempts: 3);
    }

    /**
     * Inventory posting key of a confirmation: company-scoped (posting_requests keys are global) and within the
     * 100 characters of the column: "dropship-confirm:{company}:{uuid}" is at most 17 + 20 + 1 + 36 = 74.
     */
    public static function postingKey(int $companyId, string $uuid): string
    {
        return "dropship-confirm:{$companyId}:{$uuid}";
    }

    /**
     * Drop-ship clearing of DS delivery lines, in pesos (4 dp per line): the delivered value and the customer
     * returns already shipped back to the supplier (their DS return credits the clearing account).
     *
     * @param  iterable<StockDocumentLine>  $lines
     * @param  array<int, BigDecimal>|null  $returned  returned value per line id (returnedByLine); read when null
     * @return array{delivered: BigDecimal, returned: BigDecimal}
     */
    public function clearing(iterable $lines, ?array $returned = null): array
    {
        $delivered = BigDecimal::zero();
        $ids = [];

        foreach ($lines as $line) {
            $delivered = $delivered->plus(BigDecimal::of($line->qty)->multipliedBy($line->unit_cost ?? '0')->toScale(4, RoundingMode::HalfUp));
            $ids[] = $line->id;
        }

        $returned ??= $this->returnedByLine($ids);
        $back = BigDecimal::zero();

        foreach ($ids as $id) {
            $back = $back->plus($returned[$id] ?? BigDecimal::zero());
        }

        return ['delivered' => $delivered, 'returned' => $back];
    }

    /**
     * Value of the customer returns shipped back to the supplier per DS line id, in one query.
     *
     * @param  list<int>  $lineIds
     * @return array<int, BigDecimal>
     */
    public function returnedByLine(array $lineIds): array
    {
        if ($lineIds === []) {
            return [];
        }

        $values = [];
        $rows = VendorReturnLine::query()
            ->join('vendor_returns', 'vendor_returns.id', '=', 'vendor_return_lines.vendor_return_id')
            ->whereIn('vendor_return_lines.stock_document_line_id', $lineIds)
            ->whereIn('vendor_returns.status', [VendorReturnStatus::Shipped->value, VendorReturnStatus::Settled->value])
            ->toBase()
            ->get(['vendor_return_lines.stock_document_line_id', 'vendor_return_lines.qty', 'vendor_return_lines.unit_cost']);

        foreach ($rows as $row) {
            $id = (int) $row->stock_document_line_id;
            $values[$id] = ($values[$id] ?? BigDecimal::zero())->plus(BigDecimal::of((string) $row->qty)->multipliedBy((string) $row->unit_cost)->toScale(4, RoundingMode::HalfUp));
        }

        return $values;
    }

    /**
     * DS document lines at the PO price, in the order line's unit. The cumulative delivered qty per line must stay
     * within the over-receipt tolerance (drop-ship has no over-receipt approval); lot-tracked items need the
     * supplier's lot number.
     *
     * @param  list<ConfirmLine>  $input
     * @return list<array{item_id: int, qty: string, uom_id: int, lot_no: string|null, unit_cost: string, purchase_order_line_id: int}>
     */
    private function documentLines(PurchaseOrder $order, array $input): array
    {
        $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $delivered = [];
        $lines = [];

        foreach ($input as $index => $row) {
            $orderLine = $orderLines->get($row['purchase_order_line_id']);

            if ($orderLine === null || $orderLine->line_type !== LineType::Stock || $orderLine->item_id === null) {
                throw new StockRuleException('Choose a stock line of this purchase order.', "lines.{$index}.purchase_order_line_id");
            }

            $qty = BigDecimal::of($row['qty']);

            if (! $qty->isPositive()) {
                throw new StockRuleException('Enter a qty above zero.', "lines.{$index}.qty");
            }

            $item = Item::query()->with('baseUom')->findOrFail($orderLine->item_id);
            $lotNo = trim((string) ($row['lot_no'] ?? ''));

            if ($item->isLotTracked() && $lotNo === '') {
                throw new StockRuleException("Enter the supplier's lot number of {$item->sku}.", "lines.{$index}.lot_no");
            }

            $delivered[$orderLine->id] = ($delivered[$orderLine->id] ?? BigDecimal::of($orderLine->qty_received))->plus($qty);
            $breach = $this->progress->toleranceBreach($orderLine, $delivered[$orderLine->id]);

            if ($breach !== null) {
                throw new StockRuleException(str_replace('Received qty', 'Delivered qty', $breach), "lines.{$index}.qty");
            }

            $uom = Uom::query()->findOrFail($orderLine->uom_id ?? $item->base_uom_id);

            try {
                $unitCost = $this->pricing->unitCostIn($order, $orderLine, $item, $uom);
            } catch (UomConversionException $exception) {
                throw $exception->forField("lines.{$index}.qty");
            }

            $lines[] = [
                'item_id' => $item->id,
                'qty' => (string) $qty,
                'uom_id' => $uom->id,
                'lot_no' => $item->isLotTracked() ? mb_substr($lotNo, 0, 64) : null,
                'unit_cost' => $unitCost,
                'purchase_order_line_id' => $orderLine->id,
            ];
        }

        return $lines;
    }
}
