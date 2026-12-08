<?php

namespace App\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\DocumentService;
use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Exceptions\DocumentStateException;
use App\Inventory\PostingService;
use App\Inventory\UomConverter;
use App\Models\ApprovalStep;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\StockDocumentLine;
use App\Models\SupplierInvoiceLine;
use App\Models\Uom;
use App\Models\User;
use App\Models\VendorReturn;
use App\Models\VendorReturnLine;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Purchasing\Enums\VatType;
use App\Purchasing\Enums\VendorReturnStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Returns to vendor: draft → for approval → approved → shipped back → settled (or cancelled).
 *
 * Lines come from posted, PO-linked goods receipt lines; each can be returned only up to what it received
 * minus what other (non-cancelled) returns already take. Shipping creates and posts the Inventory RV document.
 *
 * Settlement:
 * - debit memo: only the part of the returned qty that was already invoiced (and so sits in accounts payable)
 *   needs a debit memo: a draft memo (Dr AP / Cr GRNI / Cr input VAT, via DebitMemoService) is raised on shipping
 *   for that part at the return line's unit cost, and the return is settled when it is posted. The part never
 *   invoiced posts nothing (the RV document's own journal already offsets the receipt's GRNI); it just stops
 *   being billable. When nothing was invoiced there is no memo and the return settles on shipping.
 * - replacement: the returned qty is taken off the PO line's received qty so it can be received again; the
 *   return is settled on shipping (the PO is open again; the new receipt is an ordinary receipt).
 * - refund: the same debit memo is raised for the invoiced part (the supplier owes cash for what AP already
 *   recorded); the return is settled by "Mark refunded" once the supplier has paid back.
 *
 * Debit memo and refund returns raise the order line's qty_returned_credit (see PurchaseOrderLine::netReceived),
 * so invoicing and matching only ever see what was kept. A replacement lowers qty_received instead.
 *
 * Payload of create: {settlement, reason, lines: [{stock_document_line_id, qty, from_location_id?, reason_code_id?}]}
 *
 * @phpstan-type LineInput array{stock_document_line_id: int, qty: string, from_location_id?: int|null, reason_code_id?: int|null}
 * @phpstan-type CreateInput array{settlement: string, reason: string, lines: list<LineInput>}
 */
class VendorReturnService
{
    public const string PREFIX = 'RTV';

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly PurchasingNumberer $numberer,
        private readonly DocumentService $documents,
        private readonly PostingService $posting,
        private readonly DebitMemoService $memos,
        private readonly UomConverter $converter,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    /**
     * Goods receipt lines of the order that can still be returned, with the qty still returnable (receipt line unit).
     *
     * @return list<array{line: StockDocumentLine, order_line: PurchaseOrderLine, available: BigDecimal}>
     */
    public function returnable(PurchaseOrder $order): array
    {
        $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get()->keyBy('id');

        if ($orderLines->isEmpty()) {
            return [];
        }

        $lines = StockDocumentLine::query()
            ->whereIn('purchase_order_line_id', $orderLines->keys()->all())
            ->whereHas('document', fn ($query) => $query
                ->where('doc_type', $this->sourceType($order))
                // Drop-ship: the deliveries (Supplier → Customer), not earlier customer returns.
                ->when($order->is_dropship, fn ($query) => $query->where('from_location_id', Location::system(LocationType::Supplier)->id))
                ->where('status', DocumentStatus::Posted)
                ->whereNull('reversal_of_id')
                ->whereNull('reversed_by_id'))
            ->with(['document', 'item', 'uom', 'lot', 'toLocation'])
            ->orderBy('document_id')
            ->orderBy('line_no')
            ->get();
        $returned = $this->returnedQty(array_values($lines->map(fn (StockDocumentLine $line): int => $line->id)->all()));
        $rows = [];

        foreach ($lines as $line) {
            $orderLine = $orderLines->get((int) $line->getAttribute('purchase_order_line_id'));
            $available = BigDecimal::of($line->qty)->minus($returned[$line->id] ?? '0');

            if ($orderLine !== null && $available->isPositive()) {
                $rows[] = ['line' => $line, 'order_line' => $orderLine, 'available' => $available];
            }
        }

        return $rows;
    }

    /**
     * New draft return.
     *
     * @param  CreateInput  $data
     */
    public function create(PurchaseOrder $order, User $user, array $data): VendorReturn
    {
        $reason = trim($data['reason']);
        $settlement = ReturnSettlement::from($data['settlement']);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for the return.']);
        }

        return DB::transaction(function () use ($order, $user, $data, $reason, $settlement): VendorReturn {
            // The order row serialises returns of the same order, so the qty cap cannot be raced.
            $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $this->assertReturnable($order, $settlement);

            if ($data['lines'] === []) {
                throw ValidationException::withMessages(['lines' => 'Enter a qty to return on at least one line.']);
            }

            $available = [];

            foreach ($this->returnable($order) as $row) {
                $available[$row['line']->id] = $row;
            }

            $companyId = Company::current()->id;
            $return = new VendorReturn;
            $return->company_id = $companyId;
            $return->number = $this->numberer->next(self::PREFIX, $companyId, now()->year);
            $return->supplier_id = $order->supplier_id;
            $return->purchase_order_id = $order->id;
            $return->settlement = $settlement;
            $return->status = VendorReturnStatus::Draft;
            $return->reason = $reason;
            $return->created_by = $user->id;
            $return->save();

            $taken = [];

            foreach ($data['lines'] as $index => $input) {
                $row = $available[$input['stock_document_line_id']] ?? null;

                if ($row === null) {
                    $spent = StockDocumentLine::query()
                        ->whereKey($input['stock_document_line_id'])
                        ->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->select('id'))
                        ->exists();

                    throw $spent
                        ? new DocumentStateException('Nothing is left to return from this receipt line.', "lines.{$index}.qty")
                        : new DocumentStateException('Choose a posted goods receipt line of this purchase order.', "lines.{$index}.stock_document_line_id");
                }

                $qty = BigDecimal::of($input['qty']);
                $left = $row['available']->minus($taken[$row['line']->id] ?? '0');

                if (! $qty->isPositive()) {
                    throw new DocumentStateException('Enter a qty above zero.', "lines.{$index}.qty");
                }

                if ($qty->isGreaterThan($left)) {
                    throw new DocumentStateException(sprintf(
                        'Only %s %s can still be returned from %s.',
                        $left->strippedOfTrailingZeros()->toScale(max(0, $left->strippedOfTrailingZeros()->getScale())),
                        $row['line']->uom->symbol ?? '',
                        $row['line']->document->number ?? 'this receipt',
                    ), "lines.{$index}.qty");
                }

                $taken[$row['line']->id] = $qty->plus($taken[$row['line']->id] ?? '0');
                // A drop-ship customer return comes back from the customer, never from our stock.
                $location = $order->is_dropship
                    ? Location::system(LocationType::Customer)->id
                    : $this->location($input['from_location_id'] ?? null, $row['line'], $companyId, $index);

                $line = new VendorReturnLine;
                $line->vendor_return_id = $return->id;
                $line->purchase_order_line_id = $row['order_line']->id;
                $line->stock_document_line_id = $row['line']->id;
                $line->item_id = $row['line']->item_id;
                $line->lot_id = $row['line']->lot_id;
                $line->from_location_id = $location;
                $line->qty = (string) $qty->toScale(4, RoundingMode::HalfUp);
                $line->uom_id = $row['line']->uom_id;
                $line->unit_cost = (string) BigDecimal::of($row['line']->unit_cost ?? '0')->toScale(6, RoundingMode::HalfUp);
                $line->reason_code_id = $input['reason_code_id'] ?? null;
                $line->save();
            }

            ActivityLogger::record('vendor_return.created', $return, "Created return {$return->number} against {$order->number}.", [
                'purchase_order_id' => $order->id,
                'settlement' => $settlement->value,
                'lines' => count($data['lines']),
            ]);

            return $return;
        }, attempts: 3);
    }

    public function submit(VendorReturn $return, User $user): VendorReturn
    {
        return DB::transaction(function () use ($return, $user): VendorReturn {
            $return = $this->lock($return);
            $this->assertStatus($return, VendorReturnStatus::Draft, 'Only draft returns can be submitted.');

            $return->status = VendorReturnStatus::ForApproval;
            $return->submitted_by = $user->id;
            $return->submitted_at = now();
            $return->save();

            ActivityLogger::record('vendor_return.submitted', $return, "Submitted return {$return->number} for approval.", [
                'before' => ['status' => VendorReturnStatus::Draft->value],
                'after' => ['status' => VendorReturnStatus::ForApproval->value],
            ]);

            $this->approvals->start($return);

            return $return;
        }, attempts: 3);
    }

    /** Called by the approval engine (inside its transaction) after the last step is approved. */
    public function applyApproval(VendorReturn $return, User $approver): void
    {
        $return = $this->lock($return);
        $this->assertStatus($return, VendorReturnStatus::ForApproval, 'Only returns waiting for approval can be approved.');

        $return->status = VendorReturnStatus::Approved;
        $return->approved_at = now();
        $return->save();

        ActivityLogger::record('vendor_return.approved', $return, "Return {$return->number} approved.", [
            'before' => ['status' => VendorReturnStatus::ForApproval->value],
            'after' => ['status' => VendorReturnStatus::Approved->value],
        ]);
    }

    /** Called by the approval engine (inside its transaction) when a step is rejected: back to draft. */
    public function applyRejection(VendorReturn $return, User $approver, string $comment): void
    {
        $return = $this->lock($return);
        $this->assertStatus($return, VendorReturnStatus::ForApproval, 'Only returns waiting for approval can be rejected.');

        $return->status = VendorReturnStatus::Draft;
        $return->save();

        ActivityLogger::record('vendor_return.rejected', $return, "Return {$return->number} rejected and returned to draft.", [
            'comment' => $comment,
        ]);
    }

    /**
     * Ship the goods back: create and post the Inventory RV document, raise the PO line's returned qty and
     * start the settlement. One transaction: a posting failure leaves the return approved.
     */
    public function ship(VendorReturn $return, User $user): VendorReturn
    {
        return DB::transaction(function () use ($return, $user): VendorReturn {
            $return = $this->lock($return);
            $this->assertStatus($return, VendorReturnStatus::Approved, 'Only approved returns can be shipped back.');
            $order = PurchaseOrder::query()->whereKey($return->purchase_order_id)->lockForUpdate()->firstOrFail();
            $return->setRelation('order', $order);
            $this->assertReturnable($order, $return->settlement);

            $lines = $return->lines()->get();
            $this->assertStillReturnable($return, $lines, $this->sourceType($order));
            // Drop-ship: the customer sends the goods back to the supplier (DS return, Customer → Supplier,
            // Dr GRNI / Cr drop-ship clearing); otherwise our stock goes back (RV, Dr GRNI / Cr inventory).
            $document = $order->is_dropship
                ? $this->documents->createDraft($user, DocumentType::Dropship, [
                    'posting_date' => now()->toDateString(),
                    'direction' => 'return',
                    'reference' => $return->number,
                    'partner_name' => $order->dropship_customer_name,
                    'notes' => $return->reason,
                    'lines' => array_values($lines->map(fn (VendorReturnLine $line): array => [
                        'item_id' => $line->item_id,
                        'qty' => $line->qty,
                        'uom_id' => $line->uom_id,
                        'lot_id' => $line->lot_id,
                        'unit_cost' => $line->unit_cost,
                        'purchase_order_line_id' => $line->purchase_order_line_id,
                    ])->all()),
                ], $return)
                : $this->documents->createDraft($user, DocumentType::VendorReturn, [
                    'posting_date' => now()->toDateString(),
                    'reference' => $return->number,
                    'partner_name' => $order->supplier?->name,
                    'notes' => $return->reason,
                    'lines' => array_values($lines->map(fn (VendorReturnLine $line): array => [
                        'item_id' => $line->item_id,
                        'qty' => $line->qty,
                        'uom_id' => $line->uom_id,
                        'from_location_id' => $line->from_location_id,
                        'lot_id' => $line->lot_id,
                        'unit_cost' => $line->unit_cost,
                        'purchase_order_line_id' => $line->purchase_order_line_id,
                    ])->all()),
                ], $return);
            $document = $this->posting->post($document->refresh(), $user, 'vendor-return-ship-'.$return->id);

            $claim = $this->applyToOrder($return, $lines, $order);

            $return->stock_document_id = $document->id;
            $return->status = VendorReturnStatus::Shipped;
            $return->shipped_at = now();
            $return->save();

            ActivityLogger::record('vendor_return.shipped', $return, "Shipped return {$return->number} back with {$document->number}.", [
                'document_id' => $document->id,
                'document_number' => $document->number,
                'before' => ['status' => VendorReturnStatus::Approved->value],
                'after' => ['status' => VendorReturnStatus::Shipped->value],
            ]);

            $this->startSettlement($return, $user, $claim);

            return $return;
        }, attempts: 3);
    }

    /**
     * Posted goods receipt qty arrived on a purchase order line: it replaces what shipped replacement returns
     * reopened on that line, oldest return first. A return settles once all its lines are fully replaced; a
     * partial receipt leaves it shipped. Runs inside the receipt's posting transaction.
     *
     * Reversing the receipt does not un-settle a return: the replacement qty it allocated stays allocated.
     * Replacement returns only come from stock (goods receipt) lines, so deliveries never apply.
     */
    public function replacementReceived(PurchaseOrderLine $orderLine, BigDecimal $qty, string $reference): void
    {
        if (! $qty->isPositive()) {
            return;
        }

        $open = VendorReturnLine::query()
            ->select('vendor_return_lines.*')
            ->join('vendor_returns', 'vendor_returns.id', '=', 'vendor_return_lines.vendor_return_id')
            ->where('vendor_return_lines.purchase_order_line_id', $orderLine->id)
            ->where('vendor_returns.status', VendorReturnStatus::Shipped->value)
            ->where('vendor_returns.settlement', ReturnSettlement::Replacement->value)
            ->whereColumn('vendor_return_lines.qty_replaced', '<', 'vendor_return_lines.qty_reopened')
            ->orderBy('vendor_returns.shipped_at')
            ->orderBy('vendor_returns.id')
            ->orderBy('vendor_return_lines.id')
            ->lockForUpdate()
            ->get();
        $left = $qty;
        $touched = [];

        foreach ($open as $line) {
            if (! $left->isPositive()) {
                break;
            }

            $need = BigDecimal::of($line->qty_reopened)->minus($line->qty_replaced);
            $take = $need->isLessThan($left) ? $need : $left;
            $line->qty_replaced = (string) BigDecimal::of($line->qty_replaced)->plus($take)->toScale(4);
            $line->save();
            $left = $left->minus($take);
            $touched[$line->vendor_return_id] = true;
        }

        foreach (array_keys($touched) as $returnId) {
            $return = VendorReturn::query()->whereKey($returnId)->lockForUpdate()->first();
            $pending = VendorReturnLine::query()
                ->where('vendor_return_id', $returnId)
                ->whereColumn('qty_replaced', '<', 'qty_reopened')
                ->exists();

            if ($return !== null && $return->status === VendorReturnStatus::Shipped && ! $pending) {
                $this->settle($return, "Return {$return->number} settled: replacement received with {$reference}.", ['reference' => $reference]);
            }
        }
    }

    /** The supplier paid the refund back: settle a refund return. */
    public function markRefunded(VendorReturn $return, User $user): VendorReturn
    {
        return DB::transaction(function () use ($return, $user): VendorReturn {
            $return = $this->lock($return);
            $this->assertStatus($return, VendorReturnStatus::Shipped, 'Only returns shipped back can be marked refunded.');

            if ($return->settlement !== ReturnSettlement::Refund) {
                throw new DocumentStateException("{$return->number} is settled by a {$return->settlement->label()}, not a refund.");
            }

            $this->settle($return, "Return {$return->number} marked refunded.", ['by' => $user->id]);

            return $return;
        }, attempts: 3);
    }

    /** Called when a debit memo is posted: the return it was raised for is settled. */
    public function memoPosted(DebitMemo $memo): void
    {
        if ($memo->vendor_return_id === null) {
            return;
        }

        $return = VendorReturn::query()->whereKey($memo->vendor_return_id)->lockForUpdate()->first();

        if ($return === null || $return->status !== VendorReturnStatus::Shipped || $return->settlement !== ReturnSettlement::DebitMemo) {
            return;
        }

        $this->settle($return, "Return {$return->number} settled by debit memo {$memo->number}.", ['debit_memo_id' => $memo->id]);
    }

    public function cancel(VendorReturn $return, User $user, string $reason): VendorReturn
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'Give a reason for cancelling.']);
        }

        return DB::transaction(function () use ($return, $user, $reason): VendorReturn {
            $return = $this->lock($return);

            if (! $return->status->isCancellable()) {
                throw new DocumentStateException("A {$return->status->label()} return cannot be cancelled.");
            }

            $before = $return->status;

            ApprovalStep::query()
                ->where('company_id', $return->company_id)
                ->where('document_type', ApprovalDocumentType::VendorReturn)
                ->where('document_id', $return->id)
                ->whereIn('status', [ApprovalStepStatus::Waiting, ApprovalStepStatus::Pending])
                ->update(['status' => ApprovalStepStatus::Skipped->value, 'updated_at' => now()]);

            $return->status = VendorReturnStatus::Cancelled;
            $return->cancelled_at = now();
            $return->cancelled_by = $user->id;
            $return->cancel_reason = $reason;
            $return->save();

            ActivityLogger::record('vendor_return.cancelled', $return, "Cancelled return {$return->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => VendorReturnStatus::Cancelled->value],
                'reason' => $reason,
            ]);

            return $return;
        }, attempts: 3);
    }

    /**
     * Value of the returned goods in pesos: net, VAT (12% on lines of vatable PO lines) and total, 4 dp.
     *
     * @return array{net: string, vat: string, total: string}
     */
    public function totals(VendorReturn $return): array
    {
        $net = BigDecimal::zero();
        $vat = BigDecimal::zero();
        $rate = BigDecimal::of(PurchaseOrderCalculator::VAT_RATE);
        $lines = $return->lines()->with('orderLine')->get();

        foreach ($lines as $line) {
            $amount = BigDecimal::of($line->qty)->multipliedBy($line->unit_cost)->toScale(4, RoundingMode::HalfUp);
            $net = $net->plus($amount);

            if ($line->orderLine?->vat_type === VatType::Vatable) {
                $vat = $vat->plus($amount->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp));
            }
        }

        return [
            'net' => (string) $net->toScale(4),
            'vat' => (string) $vat->toScale(4),
            'total' => (string) $net->plus($vat)->toScale(4),
        ];
    }

    /**
     * Return qty per receipt line from returns that still count (not cancelled).
     *
     * @param  list<int>  $receiptLineIds
     * @return array<int, string>
     */
    public function returnedQty(array $receiptLineIds): array
    {
        if ($receiptLineIds === []) {
            return [];
        }

        /** @var array<int, string> $sums */
        $sums = VendorReturnLine::query()
            ->join('vendor_returns', 'vendor_returns.id', '=', 'vendor_return_lines.vendor_return_id')
            ->whereIn('vendor_return_lines.stock_document_line_id', $receiptLineIds)
            ->whereIn('vendor_returns.status', array_map(fn (VendorReturnStatus $status): string => $status->value, VendorReturnStatus::counting()))
            ->groupBy('vendor_return_lines.stock_document_line_id')
            ->selectRaw('vendor_return_lines.stock_document_line_id as line_id, sum(vendor_return_lines.qty) as total')
            ->pluck('total', 'line_id')
            ->map(fn (mixed $value): string => (string) BigDecimal::of((string) $value)->toScale(4))
            ->all();

        return $sums;
    }

    /**
     * PO line qty_returned goes up. A replacement also takes the qty off received so it can be received again;
     * a debit memo or refund return raises qty_returned_credit instead. Returns the claim for the part of the
     * credit-type returns that was already invoiced: invoiced × (net received before − after), valued at the
     * return line's unit cost.
     *
     * @param  Collection<int, VendorReturnLine>  $lines
     * @return array{net: string, vat: string, total: string}
     */
    private function applyToOrder(VendorReturn $return, Collection $lines, PurchaseOrder $order): array
    {
        $net = BigDecimal::zero();
        $vat = BigDecimal::zero();
        $rate = BigDecimal::of(PurchaseOrderCalculator::VAT_RATE);
        $orderLines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

        foreach ($lines as $line) {
            $orderLine = $orderLines->get($line->purchase_order_line_id);

            if ($orderLine === null) {
                throw new DocumentStateException("A line of {$return->number} points to a purchase order line that no longer exists.", 'document');
            }

            $qty = $this->inOrderUnit($line, $orderLine);
            $orderLine->qty_returned = (string) BigDecimal::of($orderLine->qty_returned)->plus($qty)->toScale(4);

            if ($return->settlement === ReturnSettlement::Replacement) {
                $received = BigDecimal::of($orderLine->qty_received)->minus($qty);

                if ($received->isNegative() || $received->isLessThan($orderLine->qty_invoiced)) {
                    throw new DocumentStateException("Line {$orderLine->line_no} of {$order->number} is already invoiced for more than would stay received. Void the supplier invoice first.", 'document');
                }

                $orderLine->qty_received = (string) $received->toScale(4);
                $line->qty_reopened = (string) $qty->toScale(4);
                $line->save();

                continue;
            }

            $invoiced = BigDecimal::of($orderLine->qty_invoiced);
            $netBefore = $orderLine->netReceived();
            $orderLine->qty_returned_credit = (string) BigDecimal::of($orderLine->qty_returned_credit)->plus($qty)->toScale(4);
            $over = fn (BigDecimal $kept): BigDecimal => $invoiced->isGreaterThan($kept) ? $invoiced->minus($kept) : BigDecimal::zero();
            $pending = $this->unpostedInvoiceQty($orderLine->id);

            if ($pending->isPositive() && $invoiced->plus($pending)->isGreaterThan($orderLine->netReceived())) {
                throw new DocumentStateException("Line {$orderLine->line_no} of {$order->number} has a supplier invoice that is not posted yet and would bill more than stays received after this return. Cancel or correct that invoice first.", 'document');
            }

            $part = $over($orderLine->netReceived())->minus($over($netBefore));
            $part = $part->isGreaterThan($qty) ? $qty : $part;

            if ($part->isPositive()) {
                // $part is in PO-line units; unit_cost is per return-line UoM, so take the share of the return line.
                $amount = $part->multipliedBy($line->qty)->multipliedBy($line->unit_cost)->dividedBy($qty, 4, RoundingMode::HalfUp);
                $net = $net->plus($amount);

                if ($orderLine->vat_type === VatType::Vatable) {
                    $vat = $vat->plus($amount->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp));
                }
            }
        }

        foreach ($orderLines as $orderLine) {
            if ($orderLine->isDirty()) {
                $orderLine->save();
            }
        }

        if ($return->settlement === ReturnSettlement::Replacement) {
            $this->progress->refreshStatus($order);
        } else {
            // Credit returns lower what is billable, which can complete billing.
            app(PurchaseOrderBilling::class)->refresh($order);
        }

        return ['net' => (string) $net->toScale(4), 'vat' => (string) $vat->toScale(4), 'total' => (string) $net->plus($vat)->toScale(4)];
    }

    /** @param  array{net: string, vat: string, total: string}  $claim the invoiced part of the return */
    private function startSettlement(VendorReturn $return, User $user, array $claim): void
    {
        // A replacement stays shipped until the replacement goods are received (see replacementReceived()).
        if ($return->settlement === ReturnSettlement::Replacement) {
            return;
        }

        $totals = $claim;

        if (! BigDecimal::of($totals['total'])->isPositive()) {
            // Nothing invoiced (or zero cost): no payable to reverse. A refund still waits for the cash.
            if ($return->settlement === ReturnSettlement::DebitMemo) {
                $this->settle($return, "Return {$return->number} settled: nothing was invoiced for the returned goods, so no debit memo is needed.", []);
            }

            return;
        }

        $memo = $this->memos->createDraft($user, $return->supplier ?? throw new DocumentStateException('The return has no supplier.'), [
            'amount' => $totals['net'],
            'vat_amount' => $totals['vat'],
            'currency' => 'PHP',
            'fx_rate' => '1',
            'reason' => "Return {$return->number}: {$return->reason}",
        ], null, $return->id);

        ActivityLogger::record('vendor_return.debit_memo_raised', $return, "Raised debit memo {$memo->number} for return {$return->number}.", [
            'debit_memo_id' => $memo->id,
            'total' => $memo->total,
        ]);
    }

    /** @param  array<string, mixed>  $properties */
    private function settle(VendorReturn $return, string $description, array $properties): void
    {
        $return->status = VendorReturnStatus::Settled;
        $return->settled_at = now();
        $return->save();

        ActivityLogger::record('vendor_return.settled', $return, $description, [
            ...$properties,
            'after' => ['status' => VendorReturnStatus::Settled->value],
        ]);
    }

    private function assertReturnable(PurchaseOrder $order, ReturnSettlement $settlement): void
    {
        if ($order->status === PurchaseOrderStatus::Cancelled || $order->status === PurchaseOrderStatus::Draft) {
            throw new DocumentStateException("Purchase order {$order->number} is {$order->status->label()}; nothing can be returned against it.");
        }

        if ($settlement === ReturnSettlement::Replacement && ! $this->progress->isReceivable($order)) {
            throw new DocumentStateException("{$order->number} is {$order->status->label()}, so a replacement cannot be received against it. Choose a debit memo or a refund.", 'settlement');
        }
    }

    /**
     * Shipping re-checks what creating checked: each receipt line is locked and must still be a posted,
     * unreversed receipt with the qty (all returns together) still within what it received.
     *
     * @param  Collection<int, VendorReturnLine>  $lines
     */
    private function assertStillReturnable(VendorReturn $return, Collection $lines, DocumentType $sourceType): void
    {
        $ids = array_values($lines->pluck('stock_document_line_id')->unique()->all());
        $receipts = StockDocumentLine::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->with('document')->get()->keyBy('id');
        $returned = $this->returnedQty($ids);

        foreach ($lines as $index => $line) {
            $receipt = $receipts->get($line->stock_document_line_id);
            $document = $receipt?->document;

            if ($receipt === null || $document === null || $document->doc_type !== $sourceType || $document->status !== DocumentStatus::Posted || $document->reversal_of_id !== null || $document->reversed_by_id !== null) {
                throw new DocumentStateException("{$return->number}: the goods receipt of line ".($index + 1).' is no longer posted (it was reversed), so it cannot be returned. Cancel this return.', 'document');
            }

            if (BigDecimal::of($returned[$receipt->id] ?? '0')->isGreaterThan($receipt->qty)) {
                throw new DocumentStateException("{$return->number}: line ".($index + 1)." returns more than {$document->number} received. Cancel this return.", 'document');
            }
        }
    }

    /** Documents a return is taken from: goods receipts, or drop-ship deliveries on a drop-ship order. */
    private function sourceType(PurchaseOrder $order): DocumentType
    {
        return $order->is_dropship ? DocumentType::Dropship : DocumentType::Receipt;
    }

    /** Qty on supplier invoices of the PO line that are not posted or voided yet (draft, matched, exception, on hold). */
    private function unpostedInvoiceQty(int $orderLineId): BigDecimal
    {
        $sum = SupplierInvoiceLine::query()
            ->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_lines.supplier_invoice_id')
            ->where('supplier_invoice_lines.purchase_order_line_id', $orderLineId)
            ->whereIn('supplier_invoices.status', [SupplierInvoiceStatus::Draft->value, SupplierInvoiceStatus::Matched->value, SupplierInvoiceStatus::Exception->value, SupplierInvoiceStatus::OnHold->value])
            ->sum('supplier_invoice_lines.qty');

        return BigDecimal::of((string) $sum);
    }

    private function assertStatus(VendorReturn $return, VendorReturnStatus $expected, string $message): void
    {
        if ($return->status !== $expected) {
            throw new DocumentStateException("{$message} {$return->number} is {$return->status->label()}.");
        }
    }

    private function lock(VendorReturn $return): VendorReturn
    {
        return VendorReturn::query()->whereKey($return->id)->lockForUpdate()->firstOrFail();
    }

    /** The return line's qty in the purchase order line's unit (4 dp), via the base unit when the units differ. */
    private function inOrderUnit(VendorReturnLine $line, PurchaseOrderLine $orderLine): BigDecimal
    {
        if ($orderLine->uom_id === null || $orderLine->uom_id === $line->uom_id) {
            return BigDecimal::of($line->qty);
        }

        $item = Item::query()->with('baseUom')->findOrFail($line->item_id);
        $base = $this->converter->toBase($item, Uom::query()->findOrFail($line->uom_id), $line->qty);
        $factor = $this->converter->factor($item, Uom::query()->findOrFail($orderLine->uom_id));

        return BigDecimal::of($base)->dividedBy($factor, 4, RoundingMode::HalfUp);
    }

    private function location(?int $requested, StockDocumentLine $receiptLine, int $companyId, int $index): int
    {
        $id = $requested ?? $receiptLine->to_location_id;
        $exists = $id !== null && Location::query()->where('company_id', $companyId)->whereKey($id)->exists();

        if (! $exists) {
            throw new DocumentStateException('Choose where the goods are returned from.', "lines.{$index}.from_location_id");
        }

        return (int) $id;
    }
}
