<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceLine;
use App\Models\User;
use App\Purchasing\Enums\DebitMemoStatus;
use App\Purchasing\Enums\InvoiceResolution;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier invoices against purchase order lines: draft → matched | exception (→ on hold) → posted, and voided.
 *
 * Payload (create, update): {supplier_invoice_no, invoice_date, due_date?, fx_rate?, notes?,
 *  lines: [{purchase_order_line_id, qty, unit_price}]}. VAT type and EWT come from the PO line.
 *
 * Posting writes Dr GRNI (qty × PO net price, limited to received-not-invoiced qty in 3-way) / Dr input VAT /
 * Dr purchase price variance (the rest of the invoice net) / Cr AP, all × fx rate. EWT is stored, not posted:
 * it is withheld at payment.
 *
 * @phpstan-import-type MatchInput from InvoiceMatcher
 * @phpstan-import-type LineResult from InvoiceMatcher
 */
class SupplierInvoiceService
{
    public const string PREFIX = 'SI';

    /** Purchase order statuses that may be invoiced. */
    public const array INVOICEABLE = [
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
        PurchaseOrderStatus::Billed,
    ];

    public const string SOD_MESSAGE = 'The person who recorded this invoice cannot accept its difference.';

    public const string POST_SOD_MESSAGE = 'The person who recorded or resolved this invoice cannot post it.';

    public function __construct(
        private readonly PurchasingNumberer $numberer,
        private readonly InvoiceMatcher $matcher,
        private readonly PurchaseJournal $journal,
        private readonly PurchaseOrderBilling $billing,
        private readonly DebitMemoService $debitMemos,
    ) {}

    /** @param array<string, mixed> $data */
    public function create(User $user, array $data, bool $match): SupplierInvoice
    {
        return DB::transaction(function () use ($user, $data, $match): SupplierInvoice {
            $companyId = Company::current()->id;
            $built = $this->build($data, null);

            $invoice = new SupplierInvoice;
            $invoice->company_id = $companyId;
            $invoice->number = $this->numberer->next(self::PREFIX, $companyId, now()->year);
            $invoice->supplier_id = $built['supplier']->id;
            $invoice->match_mode = $built['supplier']->match_mode;
            $invoice->status = SupplierInvoiceStatus::Draft;
            $invoice->created_by = $user->id;
            $invoice->updated_by = $user->id;
            $this->fill($invoice, $built);
            $invoice->save();
            $this->syncLines($invoice, $built['lines']);

            ActivityLogger::record('supplier_invoice.created', $invoice, "Recorded supplier invoice {$invoice->supplier_invoice_no} as {$invoice->number}.", [
                'after' => ['total' => $invoice->total, 'lines' => count($built['lines'])],
            ]);

            if ($match) {
                $this->applyMatch($invoice);
            }

            return $invoice;
        }, attempts: 3);
    }

    /** @param array<string, mixed> $data */
    public function update(SupplierInvoice $invoice, User $user, array $data, bool $match): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user, $data, $match): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $this->assertOpen($invoice);

            if ($invoice->resolution === InvoiceResolution::DebitMemo) {
                throw new DocumentStateException('A debit memo was raised for this invoice, so it can no longer be edited. Cancel it and record it again instead.');
            }

            $before = ['total' => $invoice->total, 'status' => $invoice->status->value];
            $built = $this->build($data, $invoice);

            if ($built['supplier']->id !== $invoice->supplier_id) {
                throw new DocumentStateException('The purchase orders on an invoice must stay with the same supplier.', 'lines');
            }

            $this->fill($invoice, $built);
            $invoice->status = SupplierInvoiceStatus::Draft;
            $invoice->exception_type = null;
            $invoice->hold_reason = null;
            $this->clearResolution($invoice);
            $invoice->updated_by = $user->id;
            $invoice->save();
            $this->syncLines($invoice, $built['lines']);

            ActivityLogger::record('supplier_invoice.updated', $invoice, "Updated supplier invoice {$invoice->number}.", [
                'before' => $before,
                'after' => ['total' => $invoice->total],
            ]);

            if ($match) {
                $this->applyMatch($invoice);
            }

            return $invoice;
        }, attempts: 3);
    }

    /**
     * Run matching for a draft, or again for an exception / held invoice (e.g. after the goods arrived).
     */
    public function match(SupplierInvoice $invoice, User $user): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user): SupplierInvoice {
            $invoice = $this->lock($invoice);

            if (! in_array($invoice->status, [SupplierInvoiceStatus::Draft, SupplierInvoiceStatus::Exception, SupplierInvoiceStatus::OnHold], true)) {
                throw new DocumentStateException("{$invoice->status->label()} invoices are not matched again.");
            }

            $invoice->updated_by = $user->id;
            $this->applyMatch($invoice);

            return $invoice;
        }, attempts: 3);
    }

    public function hold(SupplierInvoice $invoice, User $user, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);

            if (! in_array($invoice->status, [SupplierInvoiceStatus::Exception, SupplierInvoiceStatus::Matched, SupplierInvoiceStatus::OnHold], true)) {
                throw new DocumentStateException("{$invoice->status->label()} invoices cannot be put on hold.");
            }

            $before = $invoice->status;
            $invoice->status = SupplierInvoiceStatus::OnHold;
            $invoice->hold_reason = $reason;
            $invoice->updated_by = $user->id;
            $invoice->save();

            ActivityLogger::record('supplier_invoice.held', $invoice, "Put supplier invoice {$invoice->number} on hold.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => SupplierInvoiceStatus::OnHold->value],
                'reason' => $reason,
            ]);

            return $invoice;
        }, attempts: 3);
    }

    /**
     * Ask the supplier for a credit memo: the invoice stays on hold until it is corrected and matched again.
     */
    public function requestCreditMemo(SupplierInvoice $invoice, User $user, ?string $note): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user, $note): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $this->assertNeedsDecision($invoice);

            $before = $invoice->status;
            $invoice->status = SupplierInvoiceStatus::OnHold;
            $invoice->hold_reason = $note !== null && $note !== '' ? $note : 'Waiting for a credit memo from the supplier.';
            $invoice->resolution = InvoiceResolution::CreditMemoRequested;
            $invoice->resolved_by = $user->id;
            $invoice->resolved_at = now();
            $invoice->updated_by = $user->id;
            $invoice->save();

            ActivityLogger::record('supplier_invoice.credit_memo_requested', $invoice, "Asked the supplier for a credit memo on {$invoice->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => SupplierInvoiceStatus::OnHold->value],
            ]);

            return $invoice;
        }, attempts: 3);
    }

    /**
     * Accept a price or quantity difference over tolerance (purchasing.match.override, checked by the caller).
     * Separation of duties: the person who recorded the invoice may not accept its difference.
     *
     * @throws AuthorizationException
     */
    public function acceptDifference(SupplierInvoice $invoice, User $user): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $this->assertNeedsDecision($invoice);
            $this->assertResolvable($invoice);

            if ($invoice->created_by === $user->id) {
                throw new AuthorizationException(self::SOD_MESSAGE);
            }

            $variance = BigDecimal::zero();

            foreach ($this->lines($invoice) as $line) {
                $line->variance_amount = $this->variance($invoice, $line, $this->orderLine($line));
                $line->save();
                $variance = $variance->plus($line->variance_amount);
            }

            $before = $invoice->status;
            $invoice->status = SupplierInvoiceStatus::Matched;
            $invoice->hold_reason = null;
            $invoice->resolution = InvoiceResolution::AcceptDifference;
            $invoice->resolved_by = $user->id;
            $invoice->resolved_at = now();
            $invoice->updated_by = $user->id;
            $invoice->save();

            ActivityLogger::record('supplier_invoice.difference_accepted', $invoice, "Accepted the difference on {$invoice->number}: {$invoice->currency} {$variance} to price variance.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => SupplierInvoiceStatus::Matched->value],
                'variance' => (string) $variance,
                'exception_type' => $invoice->exception_type?->value,
            ]);

            return $invoice;
        }, attempts: 3);
    }

    /**
     * Pay at PO price, debit memo the rest: failing lines are rewritten to the PO price (when billed higher)
     * and to the qty that may still be invoiced; a draft debit memo carries the over-billed amount incl. VAT.
     */
    public function payAtPoPrice(SupplierInvoice $invoice, User $user): DebitMemo
    {
        return DB::transaction(function () use ($invoice, $user): DebitMemo {
            $invoice = $this->lock($invoice);
            $this->assertNeedsDecision($invoice);
            $this->assertResolvable($invoice);

            $lines = $this->lines($invoice);
            $oldNet = BigDecimal::of($invoice->subtotal);
            $oldVat = BigDecimal::of($invoice->vat_amount);
            $changes = [];

            foreach ($this->adjustments($invoice, $lines) as $adjustment) {
                $line = $adjustment['line'];
                $line->billed_qty = $line->qty;
                $line->billed_unit_price = $line->unit_price;
                $line->qty = $adjustment['qty'];
                $line->unit_price = $adjustment['unit_price'];
                $this->applyAmounts($line, $adjustment['amounts']);
                $line->match_status = MatchStatus::Ok;
                $line->save();
                $changes[] = "line {$line->line_no}: billed above the PO price or qty";
            }

            $this->recalculate($invoice, $lines);
            $amount = $oldNet->minus($invoice->subtotal);
            $vat = $oldVat->minus($invoice->vat_amount);

            if (! $amount->plus($vat)->isPositive()) {
                throw new DocumentStateException('Nothing is over-billed at the PO price; accept the difference or hold the invoice instead.');
            }

            $memo = $this->debitMemos->createDraft($user, $this->supplier($invoice), [
                'amount' => (string) $amount,
                'vat_amount' => (string) $vat,
                'currency' => $invoice->currency,
                'fx_rate' => $invoice->fx_rate,
                'reason' => "Over-billing on supplier invoice {$invoice->supplier_invoice_no} ({$invoice->number}): ".implode('; ', $changes).'.',
            ], $invoice);

            $before = $invoice->status;
            $invoice->status = SupplierInvoiceStatus::Matched;
            $invoice->hold_reason = null;
            $invoice->resolution = InvoiceResolution::DebitMemo;
            $invoice->resolved_by = $user->id;
            $invoice->resolved_at = now();
            $invoice->updated_by = $user->id;
            $invoice->save();

            ActivityLogger::record('supplier_invoice.debit_memo_raised', $invoice, "Set {$invoice->number} to the PO price and raised debit memo {$memo->number}.", [
                'before' => ['status' => $before->value],
                'after' => ['status' => SupplierInvoiceStatus::Matched->value, 'total' => $invoice->total],
                'debit_memo' => $memo->number,
            ]);

            return $memo;
        }, attempts: 3);
    }

    /**
     * Post a matched invoice. Re-checks everything inside the transaction: the person who recorded or
     * resolved it may not post it, no order may be cancelled, and every line must still match today's PO
     * quantities (net of returns) unless its difference was accepted or settled by a debit memo.
     *
     * GRNI is cleared at the receiving rate (the PO's fx rate); the rest of the invoice net, including the
     * exchange difference to the invoice rate, goes to purchase price variance.
     *
     * @throws AuthorizationException
     */
    public function post(SupplierInvoice $invoice, User $user): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user): SupplierInvoice {
            $invoice = $this->lock($invoice);

            if ($invoice->status !== SupplierInvoiceStatus::Matched) {
                throw new DocumentStateException('Only matched invoices can be posted. Resolve the exception first.');
            }

            if ($invoice->created_by === $user->id || $invoice->resolved_by === $user->id) {
                throw new AuthorizationException(self::POST_SOD_MESSAGE);
            }

            $settings = PurchasingSetting::current();
            // Lock the PO lines first so the match below reads the quantities this post will use.
            PurchaseOrderLine::query()
                ->whereIn('id', SupplierInvoiceLine::query()->where('supplier_invoice_id', $invoice->id)->select('purchase_order_line_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $lines = $this->lines($invoice);

            foreach ($lines as $line) {
                $order = $this->order($this->orderLine($line));

                if ($order->status === PurchaseOrderStatus::Cancelled) {
                    throw new DocumentStateException("{$order->number} is cancelled; {$invoice->number} cannot be posted against it.");
                }
            }

            $settled = in_array($invoice->resolution, [InvoiceResolution::AcceptDifference, InvoiceResolution::DebitMemo], true);

            if (! $settled) {
                foreach ($this->results($invoice, $lines, true) as $result) {
                    if ($result['status'] !== MatchStatus::Ok) {
                        throw new DocumentStateException('The purchase order lines changed since this invoice was matched (received qty or price). Match it again first.');
                    }
                }
            }

            $grniPeso = BigDecimal::zero();
            $rateDiffers = false;
            $orders = [];
            $differences = [];

            foreach ($lines as $line) {
                $orderLine = PurchaseOrderLine::query()->whereKey($line->purchase_order_line_id)->lockForUpdate()->firstOrFail();
                $grniQty = $this->grniQty($invoice, $line, $orderLine);
                $grniNet = $this->grniNet($orderLine, $grniQty);
                $orderRate = $this->order($orderLine)->fx_rate;
                $rateDiffers = $rateDiffers || ! BigDecimal::of($orderRate)->isEqualTo($invoice->fx_rate);
                $grniPeso = $grniPeso->plus($this->peso($grniNet, $orderRate));
                // Subcontract fee differences move on from PPV to the production order below.
                $differences[] = ['line_id' => $line->id, 'order_line' => $orderLine, 'difference' => $this->peso($line->net_amount, $invoice->fx_rate)->minus($this->peso($grniNet, $orderRate))];
                $line->variance_amount = (string) BigDecimal::of($line->net_amount)->minus($grniNet);
                $line->save();

                $orderLine->qty_invoiced = (string) BigDecimal::of($orderLine->qty_invoiced)->plus($line->qty);
                $orderLine->save();
                $orders[$orderLine->purchase_order_id] = true;
            }

            $date = $invoice->invoice_date->toDateString();
            $memo = "{$invoice->number} · supplier invoice {$invoice->supplier_invoice_no}";
            $vatPeso = $this->peso($invoice->vat_amount, $invoice->fx_rate);
            // The variance takes the rounding rest so Cr AP equals the invoice total × fx rate.
            $ppvPeso = $this->peso($invoice->total, $invoice->fx_rate)->minus($grniPeso)->minus($vatPeso);
            $ap = $settings->account('ap');

            $this->journal->record($invoice, $date, $settings->account('grni'), $ap, (string) $grniPeso, $memo);
            $this->journal->record($invoice, $date, $settings->account('input_vat'), $ap, (string) $vatPeso, $memo);
            $this->journal->record($invoice, $date, $settings->account('ppv'), $ap, (string) $ppvPeso, $memo.($rateDiffers ? ' · price and exchange variance (GRNI cleared at the PO rate)' : ' · price variance'));
            app(SubcontractService::class)->invoicePosted($invoice, $differences, $user);

            $invoice->status = SupplierInvoiceStatus::Posted;
            $invoice->posted_by = $user->id;
            $invoice->posted_at = now();
            $invoice->updated_by = $user->id;
            $invoice->save();

            foreach (array_keys($orders) as $orderId) {
                $this->billing->refresh(PurchaseOrder::query()->findOrFail($orderId));
            }

            ActivityLogger::record('supplier_invoice.posted', $invoice, "Posted supplier invoice {$invoice->number}.", [
                'before' => ['status' => SupplierInvoiceStatus::Matched->value],
                'after' => ['status' => SupplierInvoiceStatus::Posted->value],
                'ap' => (string) $this->peso($invoice->total, $invoice->fx_rate),
            ]);

            return $invoice;
        }, attempts: 3);
    }

    /** Void an invoice that was never posted. */
    public function cancel(SupplierInvoice $invoice, User $user, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);
            $this->assertOpen($invoice);

            $this->debitMemos->releaseForInvoice($invoice, $user);

            return $this->markVoided($invoice, $user, $reason, 'supplier_invoice.cancelled', "Cancelled supplier invoice {$invoice->number}.");
        }, attempts: 3);
    }

    /** Void a posted invoice: mirrored journal lines, qty invoiced given back, billed status recomputed. */
    public function void(SupplierInvoice $invoice, User $user, string $reason): SupplierInvoice
    {
        return DB::transaction(function () use ($invoice, $user, $reason): SupplierInvoice {
            $invoice = $this->lock($invoice);

            if ($invoice->status !== SupplierInvoiceStatus::Posted) {
                throw new DocumentStateException('Only posted invoices are voided this way; cancel an unposted invoice instead.');
            }

            // A vendor-return memo is not tied to the invoice, but it credits AP for goods this invoice billed.
            $returnMemo = DebitMemo::query()
                ->whereNotNull('vendor_return_id')
                ->where('status', '!=', DebitMemoStatus::Cancelled->value)
                ->whereIn('vendor_return_id', DB::table('vendor_return_lines')
                    ->whereIn('purchase_order_line_id', SupplierInvoiceLine::query()->where('supplier_invoice_id', $invoice->id)->select('purchase_order_line_id'))
                    ->select('vendor_return_id'))
                ->orderBy('id')
                ->first();

            if ($returnMemo !== null) {
                throw new DocumentStateException("Debit memo {$returnMemo->number} was raised for goods returned from the lines of {$invoice->number}, so the invoice cannot be voided. Cancel that memo or the return first.", 'reason');
            }

            $this->debitMemos->releaseForInvoice($invoice, $user);

            $date = now()->toDateString();

            foreach ($invoice->journalEntries()->get() as $entry) {
                $this->journal->record($invoice, $date, $entry->credit_account, $entry->debit_account, $entry->amount, "Void {$invoice->number}: {$reason}");
            }

            // The fee differences given back to subcontract orders carry the reversal journal's date.
            app(SubcontractService::class)->invoiceVoided($invoice, $user, CarbonImmutable::parse($date));

            $orders = [];

            foreach ($this->lines($invoice) as $line) {
                $orderLine = PurchaseOrderLine::query()->whereKey($line->purchase_order_line_id)->lockForUpdate()->firstOrFail();
                $left = BigDecimal::of($orderLine->qty_invoiced)->minus($line->qty);
                $orderLine->qty_invoiced = (string) ($left->isNegative() ? BigDecimal::zero() : $left);
                $orderLine->save();
                $orders[$orderLine->purchase_order_id] = true;
            }

            $this->markVoided($invoice, $user, $reason, 'supplier_invoice.voided', "Voided posted supplier invoice {$invoice->number}.");

            foreach (array_keys($orders) as $orderId) {
                $this->billing->refresh(PurchaseOrder::query()->findOrFail($orderId));
            }

            return $invoice;
        }, attempts: 3);
    }

    /**
     * Qty already on other invoices that are not voided, per PO line.
     *
     * @param  list<int>  $orderLineIds
     * @return array<int, string>
     */
    public function invoicedElsewhere(array $orderLineIds, ?int $exceptInvoiceId = null): array
    {
        if ($orderLineIds === []) {
            return [];
        }

        $rows = DB::table('supplier_invoice_lines')
            ->join('supplier_invoices', 'supplier_invoices.id', '=', 'supplier_invoice_lines.supplier_invoice_id')
            ->whereIn('supplier_invoice_lines.purchase_order_line_id', $orderLineIds)
            ->where('supplier_invoices.status', '!=', SupplierInvoiceStatus::Voided->value)
            ->when($exceptInvoiceId !== null, fn ($query) => $query->where('supplier_invoices.id', '!=', $exceptInvoiceId))
            ->get(['supplier_invoice_lines.purchase_order_line_id', 'supplier_invoice_lines.qty']);

        $sums = [];

        foreach ($rows as $row) {
            $id = (int) $row->purchase_order_line_id;
            $sums[$id] = (string) BigDecimal::of($sums[$id] ?? '0')->plus((string) $row->qty);
        }

        return $sums;
    }

    /**
     * What "pay at PO price" would put on the debit memo: the over-billed net, VAT and total.
     *
     * @return array{amount: string, vat_amount: string, total: string}
     */
    public function debitMemoPreview(SupplierInvoice $invoice): array
    {
        $net = BigDecimal::zero();
        $vat = BigDecimal::zero();

        foreach ($this->adjustments($invoice, $this->lines($invoice)) as $adjustment) {
            $net = $net->plus(BigDecimal::of($adjustment['line']->net_amount)->minus($adjustment['amounts']['base']));
            $vat = $vat->plus(BigDecimal::of($adjustment['line']->vat_amount)->minus($adjustment['amounts']['vat_amount']));
        }

        return ['amount' => (string) $net, 'vat_amount' => (string) $vat, 'total' => (string) $net->plus($vat)];
    }

    /**
     * Matching result per line of a saved invoice, in line order, against today's PO quantities.
     *
     * @param  Collection<int, SupplierInvoiceLine>|null  $lines
     * @return list<LineResult>
     */
    public function results(SupplierInvoice $invoice, ?Collection $lines = null, bool $postedOnly = false): array
    {
        $lines ??= $this->lines($invoice);

        return array_map($this->matcher->line(...), $this->matchInputs($invoice, $lines, $postedOnly));
    }

    /**
     * New qty, price and amounts of each failing line at the PO price: a price billed above the PO comes
     * down to the PO price, a qty over tolerance comes down to what may still be invoiced.
     *
     * @param  Collection<int, SupplierInvoiceLine>  $lines
     * @return list<array{line: SupplierInvoiceLine, qty: string, unit_price: string, amounts: array{amount: string, base: string, vat_amount: string, ewt_amount: string}}>
     */
    private function adjustments(SupplierInvoice $invoice, Collection $lines): array
    {
        $results = $this->results($invoice, $lines);
        $adjustments = [];

        foreach ($lines->values() as $index => $line) {
            $result = $results[$index];

            if ($result['status'] === MatchStatus::Ok) {
                continue;
            }

            $orderLine = $this->orderLine($line);
            $qty = $result['qty_ok'] ? BigDecimal::of($line->qty) : BigDecimal::of($result['qty_allowed']);
            $price = ! $result['price_ok'] && BigDecimal::of($line->unit_price)->isGreaterThan($orderLine->unit_price)
                ? BigDecimal::of($orderLine->unit_price)
                : BigDecimal::of($line->unit_price);
            $qty = (string) $qty->toScale(4);
            $price = (string) $price->toScale(6);

            $adjustments[] = [
                'line' => $line,
                'qty' => $qty,
                'unit_price' => $price,
                'amounts' => PurchaseOrderCalculator::forOrder($this->order($orderLine), PurchasingSetting::current())->line([
                    'qty' => $qty,
                    'unit_price' => $price,
                    'vat_type' => $line->vat_type,
                    'ewt_rate' => $line->ewt_rate,
                ]),
            ];
        }

        return $adjustments;
    }

    /**
     * @param  Collection<int, SupplierInvoiceLine>  $lines
     * @return list<MatchInput>
     */
    private function matchInputs(SupplierInvoice $invoice, Collection $lines, bool $postedOnly = false): array
    {
        $tolerance = $this->supplier($invoice)->effectiveTolerance(PurchasingSetting::current());
        $lines->loadMissing('orderLine');
        $elsewhere = $this->invoicedElsewhere(array_values($lines->pluck('purchase_order_line_id')->all()), $invoice->id);
        $inputs = [];

        foreach ($lines as $line) {
            $orderLine = $this->orderLine($line);
            $inputs[] = [
                'mode' => $invoice->match_mode,
                'qty' => $line->qty,
                'unit_price' => $line->unit_price,
                'po_price' => $orderLine->unit_price,
                'qty_ordered' => $orderLine->qty_ordered,
                'qty_received' => (string) $orderLine->netReceived(),
                'qty_invoiced_other' => $postedOnly ? (string) $orderLine->qty_invoiced : ($elsewhere[$orderLine->id] ?? '0'),
                'qty_pct' => $tolerance['qty_pct'],
                'price_pct' => $tolerance['price_pct'],
                'price_amount' => $tolerance['price_amount'],
            ];
        }

        return $inputs;
    }

    private function applyMatch(SupplierInvoice $invoice): void
    {
        $lines = $this->lines($invoice);
        $result = $this->matcher->match($this->matchInputs($invoice, $lines));

        foreach ($lines->values() as $index => $line) {
            $line->match_status = $result['lines'][$index]['status'];
            $line->save();
        }

        $before = $invoice->status;

        if ($result['matched']) {
            $invoice->status = SupplierInvoiceStatus::Matched;
            $invoice->exception_type = null;
            $invoice->hold_reason = null;
        } else {
            // A held invoice stays on hold while it still does not match.
            $invoice->status = $before === SupplierInvoiceStatus::OnHold ? SupplierInvoiceStatus::OnHold : SupplierInvoiceStatus::Exception;
            $invoice->exception_type = $result['exception_type'];
        }

        if ($result['matched'] || $invoice->resolution !== InvoiceResolution::CreditMemoRequested) {
            $this->clearResolution($invoice);
        }

        $invoice->save();

        ActivityLogger::record(
            $result['matched'] ? 'supplier_invoice.matched' : 'supplier_invoice.exception',
            $invoice,
            $result['matched']
                ? "Supplier invoice {$invoice->number} matches the purchase order."
                : "Supplier invoice {$invoice->number} does not match: {$invoice->exception_type?->label()}.",
            ['before' => ['status' => $before->value], 'after' => ['status' => $invoice->status->value]],
        );
    }

    /**
     * Price variance of a line: invoice net − PO net for the qty that clears GRNI.
     */
    private function variance(SupplierInvoice $invoice, SupplierInvoiceLine $line, PurchaseOrderLine $orderLine): string
    {
        $grniNet = $this->grniNet($orderLine, $this->grniQty($invoice, $line, $orderLine));

        return (string) BigDecimal::of($line->net_amount)->minus($grniNet);
    }

    /**
     * Qty that clears goods received not invoiced: in 3-way what is received and not yet invoiced (capped at
     * the line qty), in 2-way the whole line qty.
     */
    private function grniQty(SupplierInvoice $invoice, SupplierInvoiceLine $line, PurchaseOrderLine $orderLine): string
    {
        $qty = BigDecimal::of($line->qty);

        if ($invoice->match_mode === MatchMode::TwoWay) {
            return (string) $qty;
        }

        $open = $orderLine->netReceived()->minus($orderLine->qty_invoiced);

        return (string) ($open->isNegative() ? BigDecimal::zero() : ($open->isGreaterThan($qty) ? $qty : $open));
    }

    /**
     * Validate the payload against the PO lines and compute amounts.
     *
     * @param  array<string, mixed>  $data
     * @return array{supplier: Supplier, supplier_invoice_no: string, invoice_date: string, due_date: string, currency: string, fx_rate: string, notes: string|null, lines: list<array<string, mixed>>, totals: array<string, string>}
     */
    private function build(array $data, ?SupplierInvoice $invoice): array
    {
        $companyId = Company::current()->id;
        $settings = PurchasingSetting::current();
        /** @var PurchaseOrderCalculator|null $calculator the VAT basis of the first order; one invoice cannot mix bases */
        $calculator = null;
        $basis = null;
        /** @var list<array{purchase_order_line_id: int|string, qty: int|float|string, unit_price: int|float|string}> $input */
        $input = is_array($data['lines'] ?? null) ? array_values($data['lines']) : [];
        $errors = [];
        $orderLines = PurchaseOrderLine::query()
            ->whereIn('id', array_map(fn (array $line): int => (int) $line['purchase_order_line_id'], $input))
            ->with('order')
            ->get()
            ->keyBy('id');

        $supplierId = null;
        $currency = null;
        $fxRate = null;
        $seen = [];
        $lines = [];

        foreach ($input as $index => $row) {
            $orderLine = $orderLines->get((int) $row['purchase_order_line_id']);
            $order = $orderLine?->order;

            if ($orderLine === null || $order === null || $order->company_id !== $companyId) {
                $errors["lines.{$index}.purchase_order_line_id"] = 'Choose a line of a purchase order.';

                continue;
            }

            if (isset($seen[$orderLine->id])) {
                $errors["lines.{$index}.purchase_order_line_id"] = 'This PO line is already on the invoice.';

                continue;
            }

            $seen[$orderLine->id] = true;

            if (! in_array($order->status, self::INVOICEABLE, true)) {
                $errors["lines.{$index}.purchase_order_line_id"] = "{$order->number} is {$order->status->label()} and cannot be invoiced.";

                continue;
            }

            $supplierId ??= $order->supplier_id;
            $currency ??= $order->currency;
            $fxRate ??= $order->fx_rate;

            if ($order->supplier_id !== $supplierId || $order->currency !== $currency) {
                $errors["lines.{$index}.purchase_order_line_id"] = 'One invoice covers purchase orders of one supplier in one currency.';

                continue;
            }

            $basis ??= $order->prices_include_vat;

            if ($order->prices_include_vat !== $basis) {
                $errors["lines.{$index}.purchase_order_line_id"] = "{$order->number} prices ".($order->prices_include_vat ? 'include' : 'exclude').' VAT, unlike the other purchase orders on this invoice; invoice them separately.';

                continue;
            }

            $calculator ??= PurchaseOrderCalculator::forOrder($order, $settings);

            $qty = BigDecimal::of((string) $row['qty'])->toScale(4, RoundingMode::HalfUp);

            if (! $qty->isPositive()) {
                continue;
            }

            $price = (string) BigDecimal::of((string) $row['unit_price'])->toScale(6, RoundingMode::HalfUp);
            $lines[] = [
                'purchase_order_line_id' => $orderLine->id,
                'qty' => (string) $qty,
                'unit_price' => $price,
                'vat_type' => $orderLine->vat_type,
                'ewt_atc' => $orderLine->ewt_atc,
                'ewt_rate' => $orderLine->ewt_rate,
                ...$calculator->line([
                    'qty' => (string) $qty,
                    'unit_price' => $price,
                    'vat_type' => $orderLine->vat_type,
                    'ewt_rate' => $orderLine->ewt_rate,
                ]),
            ];
        }

        if ($errors === [] && $lines === []) {
            $errors['lines'] = 'Enter a quantity on at least one line.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $supplier = Supplier::query()->where('company_id', $companyId)->findOrFail($supplierId);
        $number = trim((string) $data['supplier_invoice_no']);
        $duplicate = SupplierInvoice::query()
            ->where('company_id', $companyId)
            ->where('supplier_id', $supplier->id)
            ->whereRaw('lower(supplier_invoice_no) = ?', [mb_strtolower($number)])
            ->where('status', '!=', SupplierInvoiceStatus::Voided->value)
            ->when($invoice !== null, fn ($query) => $query->whereKeyNot($invoice?->id))
            ->value('number');

        if (is_string($duplicate)) {
            throw ValidationException::withMessages([
                'supplier_invoice_no' => "Invoice {$number} from {$supplier->name} is already recorded as {$duplicate}.",
            ]);
        }

        $invoiceDate = Carbon::parse((string) $data['invoice_date'])->toDateString();
        $due = $data['due_date'] ?? null;
        $foreign = $currency !== 'PHP';
        $given = $data['fx_rate'] ?? null;
        $rate = ! $foreign ? '1' : ((is_string($given) || is_numeric($given)) && (string) $given !== '' ? (string) $given : (string) $fxRate);

        $totals = ($calculator ?? PurchaseOrderCalculator::forSettings($settings))->calculate(array_map(fn (array $line): array => [
            'qty' => $line['qty'],
            'unit_price' => $line['unit_price'],
            'vat_type' => $line['vat_type'],
            'ewt_rate' => $line['ewt_rate'],
        ], $lines))['totals'];

        return [
            'supplier' => $supplier,
            'supplier_invoice_no' => $number,
            'invoice_date' => $invoiceDate,
            'due_date' => is_string($due) && $due !== ''
                ? Carbon::parse($due)->toDateString()
                : Carbon::parse($invoiceDate)->addDays($supplier->payment_terms_days)->toDateString(),
            'currency' => (string) $currency,
            'fx_rate' => (string) BigDecimal::of($rate)->toScale(6, RoundingMode::HalfUp),
            'notes' => is_string($data['notes'] ?? null) && $data['notes'] !== '' ? $data['notes'] : null,
            'lines' => $lines,
            'totals' => $totals,
        ];
    }

    /** @param array{supplier_invoice_no: string, invoice_date: string, due_date: string, currency: string, fx_rate: string, notes: string|null, totals: array<string, string>} $built */
    private function fill(SupplierInvoice $invoice, array $built): void
    {
        $invoice->supplier_invoice_no = $built['supplier_invoice_no'];
        $invoice->invoice_date = Carbon::parse($built['invoice_date']);
        $invoice->due_date = Carbon::parse($built['due_date']);
        $invoice->currency = $built['currency'];
        $invoice->fx_rate = $built['fx_rate'];
        $invoice->notes = $built['notes'];
        $invoice->subtotal = $built['totals']['subtotal'];
        $invoice->vat_amount = $built['totals']['vat_amount'];
        $invoice->ewt_amount = $built['totals']['ewt_amount'];
        $invoice->total = $built['totals']['total'];
        $invoice->net_payable = $built['totals']['net_payable'];
    }

    /** @param list<array<string, mixed>> $lines */
    private function syncLines(SupplierInvoice $invoice, array $lines): void
    {
        // Lines of an unposted invoice are working data: replace them wholesale.
        SupplierInvoiceLine::query()->where('supplier_invoice_id', $invoice->id)->delete();

        foreach ($lines as $index => $data) {
            $line = new SupplierInvoiceLine([
                'line_no' => $index + 1,
                'purchase_order_line_id' => $data['purchase_order_line_id'],
                'qty' => $data['qty'],
                'unit_price' => $data['unit_price'],
                'vat_type' => $data['vat_type'],
                'ewt_atc' => $data['ewt_atc'],
                'ewt_rate' => $data['ewt_rate'],
            ]);
            $this->applyAmounts($line, $data);
            $line->supplier_invoice_id = $invoice->id;
            $line->save();
        }

        $invoice->unsetRelation('lines');
    }

    /** @param array<string, mixed> $amounts */
    private function applyAmounts(SupplierInvoiceLine $line, array $amounts): void
    {
        $line->amount = (string) $amounts['amount'];
        $line->net_amount = (string) $amounts['base'];
        $line->vat_amount = (string) $amounts['vat_amount'];
        $line->ewt_amount = (string) $amounts['ewt_amount'];
    }

    /** @param Collection<int, SupplierInvoiceLine> $lines */
    private function recalculate(SupplierInvoice $invoice, Collection $lines): void
    {
        $net = BigDecimal::zero();
        $vat = BigDecimal::zero();
        $ewt = BigDecimal::zero();

        foreach ($lines as $line) {
            $net = $net->plus($line->net_amount);
            $vat = $vat->plus($line->vat_amount);
            $ewt = $ewt->plus($line->ewt_amount);
        }

        $total = $net->plus($vat);
        $invoice->subtotal = (string) $net->toScale(4);
        $invoice->vat_amount = (string) $vat->toScale(4);
        $invoice->ewt_amount = (string) $ewt->toScale(4);
        $invoice->total = (string) $total->toScale(4);
        $invoice->net_payable = (string) $total->minus($ewt)->toScale(4);
    }

    private function markVoided(SupplierInvoice $invoice, User $user, string $reason, string $event, string $description): SupplierInvoice
    {
        $before = $invoice->status;
        $invoice->status = SupplierInvoiceStatus::Voided;
        $invoice->void_reason = $reason;
        $invoice->voided_by = $user->id;
        $invoice->voided_at = now();
        $invoice->updated_by = $user->id;
        $invoice->save();

        ActivityLogger::record($event, $invoice, $description, [
            'before' => ['status' => $before->value],
            'after' => ['status' => SupplierInvoiceStatus::Voided->value],
            'reason' => $reason,
        ]);

        return $invoice;
    }

    private function clearResolution(SupplierInvoice $invoice): void
    {
        $invoice->resolution = null;
        $invoice->resolved_by = null;
        $invoice->resolved_at = null;
    }

    private function peso(BigDecimal|string $amount, string $rate): BigDecimal
    {
        return BigDecimal::of($amount)->multipliedBy($rate)->toScale(4, RoundingMode::HalfUp);
    }

    /** @return Collection<int, SupplierInvoiceLine> */
    private function lines(SupplierInvoice $invoice): Collection
    {
        return SupplierInvoiceLine::query()->where('supplier_invoice_id', $invoice->id)->orderBy('line_no')->with('orderLine')->get();
    }

    /** Net value (4 dp) of a qty at the PO's net price: the same price receiving values goods at. */
    private function grniNet(PurchaseOrderLine $orderLine, string $qty): string
    {
        return (string) BigDecimal::of($qty)
            ->multipliedBy($orderLine->netUnitPrice($this->order($orderLine)->prices_include_vat))
            ->toScale(4, RoundingMode::HalfUp);
    }

    private function order(PurchaseOrderLine $orderLine): PurchaseOrder
    {
        return $orderLine->order ?? PurchaseOrder::query()->findOrFail($orderLine->purchase_order_id);
    }

    private function orderLine(SupplierInvoiceLine $line): PurchaseOrderLine
    {
        return $line->orderLine ?? PurchaseOrderLine::query()->findOrFail($line->purchase_order_line_id);
    }

    private function supplier(SupplierInvoice $invoice): Supplier
    {
        return $invoice->supplier ?? Supplier::query()->findOrFail($invoice->supplier_id);
    }

    private function lock(SupplierInvoice $invoice): SupplierInvoice
    {
        return SupplierInvoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    private function assertOpen(SupplierInvoice $invoice): void
    {
        if (! $invoice->status->isOpen()) {
            throw new DocumentStateException("{$invoice->status->label()} invoices cannot be changed.");
        }
    }

    private function assertNeedsDecision(SupplierInvoice $invoice): void
    {
        if (! $invoice->status->needsDecision() || $invoice->exception_type === null) {
            throw new DocumentStateException('Only invoices with a matching exception need this decision.');
        }
    }

    private function assertResolvable(SupplierInvoice $invoice): void
    {
        if ($invoice->exception_type?->isResolvable() !== true) {
            throw new DocumentStateException('Nothing was received or accepted for part of this invoice yet. Hold it, or match it again once the receipt is posted.');
        }
    }
}
