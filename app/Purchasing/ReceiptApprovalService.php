<?php

namespace App\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\ReceiptApproval;
use App\Models\StockDocument;
use App\Models\StockDocumentLine;
use App\Models\User;
use App\Purchasing\Enums\ReceiptApprovalStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Over-receipt approvals: "receiving above the ordered qty plus the tolerance needs approval". A goods
 * receipt draft that takes a stock line past the tolerance is not posted; an approval request is raised for
 * it instead. ReceiptPostingHandler lets the excess through only while an approved request covers it.
 *
 * Covers goods receipts (stock lines) only; delivery confirmations of non-stock and asset lines stay refused
 * beyond the tolerance.
 */
class ReceiptApprovalService
{
    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly ReceiptPricing $pricing,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    /**
     * Raise an approval request when the draft's lines take a purchase order line beyond the tolerance and
     * the draft is not already covered. Returns the new request, null when nothing needs approval.
     */
    public function requestIfNeeded(StockDocument $document, PurchaseOrder $order, User $user): ?ReceiptApproval
    {
        return DB::transaction(function () use ($document, $order, $user): ?ReceiptApproval {
            $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            ['lines' => $lines, 'amount' => $amount] = $this->breaches($document, $order, $orderLines);

            if ($lines === [] || $this->isCovered($document, $lines)) {
                return null;
            }

            $request = new ReceiptApproval;
            $request->company_id = Company::current()->id;
            $request->purchase_order_id = $order->id;
            $request->stock_document_id = $document->id;
            $request->lines = $lines;
            $request->amount = (string) $amount->toScale(4);
            $request->status = ReceiptApprovalStatus::ForApproval;
            $request->requested_by = $user->id;
            $request->submitted_by = $user->id;
            $request->submitted_at = now();
            $request->save();

            ActivityLogger::record('purchase_order.over_receipt_requested', $order, "Sent over-receipt on {$document->number} for approval.", [
                'document_id' => $document->id,
                'document_number' => $document->number,
                'approval_id' => $request->id,
                'lines' => $lines,
            ]);

            $this->approvals->start($request);

            return $request;
        }, attempts: 3);
    }

    /**
     * Request approval for an existing goods receipt draft (it went over the tolerance after it was created).
     *
     * @throws ValidationException when the draft is not a draft receipt of this order, is within the tolerance, or is already covered
     */
    public function requestForDraft(StockDocument $document, PurchaseOrder $order, User $user): ReceiptApproval
    {
        $isOrderReceipt = $document->doc_type === DocumentType::Receipt
            && $document->source_type === $order->getMorphClass()
            && (int) $document->source_id === $order->id;

        if (! $isOrderReceipt || $document->isReversal()) {
            throw ValidationException::withMessages(['document' => "{$document->number} is not a goods receipt of {$order->number}."]);
        }

        if ($document->status !== DocumentStatus::Draft) {
            throw ValidationException::withMessages(['document' => "{$document->number} is no longer a draft; only a draft receipt can be sent for approval."]);
        }

        $request = $this->requestIfNeeded($document, $order, $user);

        if ($request === null) {
            throw ValidationException::withMessages(['document' => "{$document->number} needs no new approval: it is within the tolerance, or an over-receipt request already covers it."]);
        }

        return $request;
    }

    /** Whether the draft goes beyond the tolerance and has no live or approved request covering its current qtys. */
    public function canRequest(StockDocument $document, PurchaseOrder $order): bool
    {
        if ($document->status !== DocumentStatus::Draft || $document->isReversal()) {
            return false;
        }

        $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->orderBy('id')->get()->keyBy('id');
        $lines = $this->breaches($document, $order, $orderLines)['lines'];

        return $lines !== [] && ! $this->isCovered($document, $lines);
    }

    /**
     * Lines of the draft that take a purchase order line beyond the tolerance, and the value of the excess.
     *
     * @param  Collection<int, PurchaseOrderLine>  $orderLines
     * @return array{lines: list<array{purchase_order_line_id: int, qty: string, cumulative: string, excess_qty: string, excess_pct: string}>, amount: BigDecimal}
     */
    private function breaches(StockDocument $document, PurchaseOrder $order, Collection $orderLines): array
    {
        $totals = [];

        foreach (StockDocumentLine::query()->where('document_id', $document->id)->orderBy('line_no')->get() as $line) {
            $orderLine = $orderLines->get((int) $line->getAttribute('purchase_order_line_id'));

            if ($orderLine === null) {
                continue;
            }

            $totals[$orderLine->id] ??= ['qty' => BigDecimal::zero(), 'cumulative' => BigDecimal::of($orderLine->qty_received)];
            $qty = $this->pricing->qtyInOrderUnit($line, $orderLine);
            $totals[$orderLine->id]['qty'] = $totals[$orderLine->id]['qty']->plus($qty);
            $totals[$orderLine->id]['cumulative'] = $totals[$orderLine->id]['cumulative']->plus($qty);
        }

        $lines = [];
        $amount = BigDecimal::zero();

        foreach ($totals as $orderLineId => $total) {
            $orderLine = $orderLines->get($orderLineId);

            if ($orderLine === null || $this->progress->toleranceBreach($orderLine, $total['cumulative']) === null) {
                continue;
            }

            $over = $total['cumulative']->minus($orderLine->qty_ordered);
            $excess = $over->isLessThan($total['qty']) ? $over : $total['qty'];
            $amount = $amount->plus($this->pricing->value($order, $orderLine, $excess));
            $lines[] = [
                'purchase_order_line_id' => $orderLineId,
                'qty' => (string) $total['qty']->toScale(4),
                'cumulative' => (string) $total['cumulative']->toScale(4),
                'excess_qty' => (string) $excess->toScale(4),
                'excess_pct' => $this->progress->overPct($orderLine, $total['cumulative']),
            ];
        }

        return ['lines' => $lines, 'amount' => $amount];
    }

    /**
     * Whether a pending request, or an approved one covering every line at its current cumulative qty, already exists.
     *
     * @param  list<array{purchase_order_line_id: int, qty: string, cumulative: string, excess_qty: string, excess_pct: string}>  $lines
     */
    private function isCovered(StockDocument $document, array $lines): bool
    {
        if (ReceiptApproval::query()->where('stock_document_id', $document->id)->where('status', ReceiptApprovalStatus::ForApproval)->exists()) {
            return true;
        }

        foreach ($lines as $line) {
            if (! $this->covers($document, $line['purchase_order_line_id'], BigDecimal::of($line['cumulative']))) {
                return false;
            }
        }

        return true;
    }

    /** Whether an approved request lets this draft take the order line to the given cumulative received qty. */
    public function covers(StockDocument $document, int $orderLineId, BigDecimal $cumulative): bool
    {
        $approved = ReceiptApproval::query()
            ->where('stock_document_id', $document->id)
            ->where('status', ReceiptApprovalStatus::Approved)
            ->get();

        foreach ($approved as $request) {
            foreach ($request->lines as $line) {
                if ($line['purchase_order_line_id'] === $orderLineId && $cumulative->isLessThanOrEqualTo($line['cumulative'])) {
                    return true;
                }
            }
        }

        return false;
    }

    /** What to do next, appended to the tolerance message when posting is refused. */
    public function hint(StockDocument $document, PurchaseOrder $order): string
    {
        $latest = ReceiptApproval::query()->where('stock_document_id', $document->id)->orderByDesc('id')->first();

        return match ($latest?->status) {
            ReceiptApprovalStatus::ForApproval => 'The over-receipt is waiting for approval.',
            ReceiptApprovalStatus::Rejected => 'The over-receipt was rejected; reduce the qty or cancel this receipt.',
            ReceiptApprovalStatus::Approved => 'The approved over-receipt does not cover this qty; reduce it to the approved qty.',
            default => "Over-receipt needs approval; use Request approval on this receipt in the Receipts list of {$order->number}.",
        };
    }

    /** Called by the approval engine (inside its transaction) after the last step is approved. */
    public function applyApproval(ReceiptApproval $request, User $approver): void
    {
        $request = $this->lock($request);
        $document = StockDocument::query()->find($request->stock_document_id);

        // The draft was cancelled or posted while waiting: nothing left to release.
        $usable = $document !== null && $document->status === DocumentStatus::Draft;
        $request->status = $usable ? ReceiptApprovalStatus::Approved : ReceiptApprovalStatus::Cancelled;
        $request->approved_at = $usable ? now() : null;
        $request->save();

        ActivityLogger::record('purchase_order.over_receipt_approved', $request->order, $usable
            ? "Over-receipt on {$document->number} approved; it can be posted."
            : 'Over-receipt approved, but the receipt is no longer a draft.', [
                'approval_id' => $request->id,
            ]);
    }

    /** Called by the approval engine (inside its transaction) when a step is rejected: the draft stays a draft. */
    public function applyRejection(ReceiptApproval $request, User $approver, string $comment): void
    {
        $request = $this->lock($request);
        $request->status = ReceiptApprovalStatus::Rejected;
        $request->save();

        ActivityLogger::record('purchase_order.over_receipt_rejected', $request->order, 'Over-receipt rejected; the receipt stays a draft.', [
            'approval_id' => $request->id,
            'comment' => $comment,
        ]);
    }

    /**
     * Called by the approval engine (inside its transaction) when the draft was cancelled or posted while the
     * request waited: the request is cancelled (the engine skips its steps).
     */
    public function cancelStale(ReceiptApproval $request): void
    {
        $request = $this->lock($request);

        if ($request->status !== ReceiptApprovalStatus::ForApproval) {
            return;
        }

        $request->status = ReceiptApprovalStatus::Cancelled;
        $request->save();

        ActivityLogger::record('purchase_order.over_receipt_cancelled', $request->order, 'Over-receipt request cancelled; the receipt is no longer a draft.', [
            'approval_id' => $request->id,
        ]);
    }

    private function lock(ReceiptApproval $request): ReceiptApproval
    {
        return ReceiptApproval::query()->with('order')->whereKey($request->id)->lockForUpdate()->firstOrFail();
    }
}
