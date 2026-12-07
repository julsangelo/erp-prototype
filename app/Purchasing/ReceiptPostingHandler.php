<?php

namespace App\Purchasing;

use App\Inventory\Enums\DocumentType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\UomConverter;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\Uom;
use App\Models\VendorReturn;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Keeps purchase order received qty in step with posted goods receipts. Runs inside Inventory's posting
 * transaction: throwing a domain exception rolls the whole post (moves, journal) back.
 *
 * Called by ReceiptEventListener for Inventory's StockDocumentPosted / StockDocumentReversed events.
 */
class ReceiptPostingHandler
{
    public function __construct(
        private readonly UomConverter $converter,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    /** A goods receipt was posted: add each PO-linked line's qty to the order line's received qty. */
    public function handlePosted(StockDocument $document): void
    {
        if ($document->doc_type !== DocumentType::Receipt || $document->isReversal()) {
            return;
        }

        $this->apply($document, $this->links($document), false);
    }

    /** A goods receipt was reversed: subtract what it added (reversal lines carry the original's PO links). */
    public function handleReversed(StockDocument $reversal, StockDocument $original): void
    {
        if ($original->doc_type !== DocumentType::Receipt) {
            return;
        }

        $open = VendorReturn::query()
            ->whereIn('status', [VendorReturnStatus::Draft, VendorReturnStatus::ForApproval, VendorReturnStatus::Approved])
            ->whereHas('lines', fn ($query) => $query->whereIn('stock_document_line_id', StockDocumentLine::query()->where('document_id', $original->id)->select('id')))
            ->orderBy('id')
            ->first();

        if ($open !== null) {
            throw new DocumentStateException("Return {$open->number} against this receipt is {$open->status->label()} and not shipped yet. Cancel it before reversing the receipt.");
        }

        $this->apply($reversal, $this->links($reversal), true);
    }

    /**
     * @param  list<array{0: StockDocumentLine, 1: int}>  $links
     */
    private function apply(StockDocument $document, array $links, bool $reversal): void
    {
        if ($links === []) {
            return;
        }

        $orderIds = PurchaseOrderLine::query()
            ->whereIn('id', array_map(fn (array $link): int => $link[1], $links))
            ->distinct()
            ->orderBy('purchase_order_id')
            ->pluck('purchase_order_id')
            ->all();
        $orders = PurchaseOrder::query()->whereIn('id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $orderLines = PurchaseOrderLine::query()->whereIn('purchase_order_id', $orderIds)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $touched = [];

        foreach ($links as [$line, $orderLineId]) {
            $field = 'lines.'.max(0, $line->line_no - 1);
            $orderLine = $orderLines->get($orderLineId);
            $order = $orderLine === null ? null : $orders->get($orderLine->purchase_order_id);

            // A dangling link never added received qty (posting refuses it), so a reversal has nothing
            // to take back and must not block the stock reversal.
            if ($reversal && ($orderLine === null || $order === null || $order->company_id !== $document->company_id)) {
                continue;
            }

            if ($orderLine === null || $order === null || $order->company_id !== $document->company_id) {
                throw new DocumentStateException("Line {$line->line_no} points to a purchase order line that no longer exists.", "{$field}.item_id");
            }

            if ($orderLine->line_type !== LineType::Stock || $orderLine->item_id !== $line->item_id) {
                throw new DocumentStateException("Line {$line->line_no} does not match line {$orderLine->line_no} of {$order->number}.", "{$field}.item_id");
            }

            $qty = $this->inOrderUnit($line, $orderLine);
            $received = BigDecimal::of($orderLine->qty_received);

            if ($reversal) {
                $received = $received->minus($qty);

                if ($received->isNegative() || $received->minus($orderLine->qty_returned_credit)->isNegative()) {
                    throw new DocumentStateException("Line {$line->line_no}: line {$orderLine->line_no} of {$order->number} has less kept (received, net of returns to the supplier) than this reversal takes back.", "{$field}.qty");
                }

                if ($received->isLessThan($orderLine->qty_invoiced)) {
                    throw new DocumentStateException("Line {$line->line_no}: line {$orderLine->line_no} of {$order->number} is already invoiced for more than would stay received. Void the supplier invoice first.", "{$field}.qty");
                }
            } else {
                $this->progress->assertReceivable($order);
                $this->progress->assertWithinTolerance($orderLine, $received->plus($qty), "{$field}.qty");
                $received = $received->plus($qty);
            }

            $orderLine->qty_received = (string) $received->toScale(4);
            $touched[$order->id] = $order;
        }

        foreach ($orderLines as $orderLine) {
            if ($orderLine->isDirty('qty_received')) {
                $orderLine->save();
            }
        }

        foreach ($touched as $order) {
            $before = $order->status;
            $after = $this->progress->refreshStatus($order) ?? $before;

            ActivityLogger::record(
                $reversal ? 'purchase_order.receipt_reversed' : 'purchase_order.received',
                $order,
                $reversal
                    ? "Goods receipt reversed by {$document->number}; received qty reduced."
                    : "Received goods with {$document->number}.",
                [
                    'document_id' => $document->id,
                    'document_number' => $document->number,
                    'before' => ['status' => $before->value],
                    'after' => ['status' => $after->value],
                ],
            );
        }
    }

    /**
     * The receipt line's qty in the purchase order line's unit (4 dp), via the base qty when the units differ.
     */
    private function inOrderUnit(StockDocumentLine $line, PurchaseOrderLine $orderLine): BigDecimal
    {
        if ($orderLine->uom_id === null || $orderLine->uom_id === $line->uom_id) {
            return BigDecimal::of($line->qty);
        }

        $item = Item::query()->with('baseUom')->findOrFail($line->item_id);
        $factor = $this->converter->factor($item, Uom::query()->findOrFail($orderLine->uom_id));

        return BigDecimal::of($line->qty_base)->dividedBy($factor, 4, RoundingMode::HalfUp);
    }

    /**
     * The document's PO-linked lines with their purchase order line id.
     *
     * @return list<array{0: StockDocumentLine, 1: int}>
     */
    private function links(StockDocument $document): array
    {
        $links = [];

        foreach (StockDocumentLine::query()->where('document_id', $document->id)->orderBy('line_no')->get() as $line) {
            $orderLineId = $this->linkOf($line);

            if ($orderLineId !== null) {
                $links[] = [$line, $orderLineId];
            }
        }

        return $links;
    }

    /** The line's purchase order link (the column is Purchasing's; the Inventory model does not declare it). */
    private function linkOf(StockDocumentLine $line): ?int
    {
        $value = $line->getAttribute('purchase_order_line_id');

        return is_numeric($value) ? (int) $value : null;
    }
}
