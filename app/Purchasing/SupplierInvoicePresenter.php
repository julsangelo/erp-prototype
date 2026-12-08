<?php

namespace App\Purchasing;

use App\Inventory\Format;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\PurchaseJournalEntry;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceLine;
use App\Models\User;
use App\Purchasing\Enums\InvoiceResolution;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\SupplierInvoiceStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Gate;

/**
 * Page props for supplier invoices, matching exceptions and debit memos. Amounts and unit prices are null
 * without purchasing.prices.view.
 *
 * @phpstan-import-type LineResult from InvoiceMatcher
 */
class SupplierInvoicePresenter
{
    public function __construct(private readonly SupplierInvoiceService $invoices) {}

    public function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    /** @return array<string, mixed> */
    public function listRow(SupplierInvoice $invoice, bool $prices): array
    {
        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'supplier_invoice_no' => $invoice->supplier_invoice_no,
            'supplier' => $invoice->supplier->name ?? '—',
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'currency' => $invoice->currency,
            'total' => $this->money($invoice->total, $prices),
            'status' => $invoice->status->value,
            'status_label' => $invoice->status->label(),
            'exception_type' => $invoice->exception_type?->value,
            'exception_label' => $invoice->exception_type?->label(),
            'orders' => $this->orderNumbers($invoice),
        ];
    }

    /** @return array<string, mixed> */
    public function show(SupplierInvoice $invoice, User $user): array
    {
        $invoice->loadMissing(['supplier', 'creator:id,name', 'resolver:id,name', 'poster:id,name', 'voider:id,name', 'lines.orderLine.order', 'lines.orderLine.item:id,sku,name', 'lines.orderLine.uom:id,symbol']);
        $prices = $this->showPrices();
        $results = $invoice->status->isOpen() ? $this->invoices->results($invoice, $invoice->lines) : null;

        return [
            'invoice' => [
                ...$this->header($invoice, $prices),
                'lines' => $invoice->lines->values()->map(fn (SupplierInvoiceLine $line, int $index): array => $this->line($invoice, $line, $results[$index] ?? null, $prices))->all(),
                'journal' => $prices ? $this->journal($invoice) : [],
                'debit_memos' => $invoice->debitMemos()->orderBy('id')->get()->map(fn (DebitMemo $memo): array => [
                    'id' => $memo->id,
                    'number' => $memo->number,
                    'status_label' => $memo->status->label(),
                    'total' => $this->money($memo->total, $prices),
                ])->all(),
            ],
            'can' => $this->abilities($invoice, $user),
        ];
    }

    /**
     * Matching exception list row and, for the selected invoice, its 3-way table and decisions.
     *
     * @return array<string, mixed>
     */
    public function exceptionRow(SupplierInvoice $invoice, bool $prices): array
    {
        $invoice->loadMissing(['supplier', 'lines.orderLine.order', 'lines.orderLine.item:id,sku,name', 'lines.orderLine.uom:id,symbol']);
        $results = $this->invoices->results($invoice, $invoice->lines);
        $over = BigDecimal::zero();
        $detail = null;

        foreach ($invoice->lines->values() as $index => $line) {
            $result = $results[$index];

            if ($result['status'] === MatchStatus::Ok) {
                continue;
            }

            $over = $over->plus($result['over_amount']);

            if ($detail === null && $result['status'] === $invoice->exception_type) {
                $detail = $this->detail($invoice, $line, $result, $prices);
            }
        }

        $first = $invoice->lines->first()?->orderLine?->order;

        return [
            ...$this->listRow($invoice, $prices),
            'order' => $first === null ? null : ['id' => $first->id, 'number' => $first->number],
            'detail' => $detail ?? ($invoice->hold_reason ?? 'On hold'),
            'over_by' => $prices && $over->isPositive() ? Format::money($over) : null,
            'hold_reason' => $invoice->hold_reason,
            'resolution' => $invoice->resolution?->label(),
        ];
    }

    /** @return array<string, mixed> */
    public function exceptionDetail(SupplierInvoice $invoice, User $user): array
    {
        $invoice->loadMissing(['supplier', 'creator:id,name', 'lines.orderLine.order', 'lines.orderLine.item:id,sku,name', 'lines.orderLine.uom:id,symbol']);
        $prices = $this->showPrices();
        $results = $this->invoices->results($invoice, $invoice->lines);
        $tolerance = $invoice->supplier?->effectiveTolerance(PurchasingSetting::current());
        $rows = [];

        foreach ($invoice->lines->values() as $index => $line) {
            $result = $results[$index];
            $orderLine = $line->orderLine;

            if ($orderLine === null) {
                continue;
            }

            $label = $this->lineLabel($orderLine);
            $unit = $orderLine->unitLabel();
            $rows[] = [
                'key' => $line->id.'-qty',
                'label' => $label.' · qty',
                'po' => $this->qty($orderLine->qty_ordered),
                'received' => $invoice->match_mode === MatchMode::ThreeWay ? $this->qty((string) $orderLine->netReceived()) : '—',
                'invoice' => $this->qty($line->qty),
                'difference' => $result['qty_ok'] && $result['status'] !== MatchStatus::NoReceipt
                    ? null
                    : ($result['status'] === MatchStatus::NoReceipt
                        ? ($orderLine->line_type === LineType::Service ? 'Not accepted yet' : 'Nothing received')
                        : '+'.$this->qty($result['qty_over']).($unit === '' ? '' : ' '.$unit).' over'),
            ];
            $rows[] = [
                'key' => $line->id.'-price',
                'label' => $label.' · price',
                'po' => $prices ? $this->price($orderLine->unit_price) : null,
                'received' => $prices && $invoice->match_mode === MatchMode::ThreeWay ? $this->price($orderLine->unit_price) : ($prices ? '—' : null),
                'invoice' => $prices ? $this->price($line->unit_price) : null,
                'difference' => $result['price_ok']
                    ? null
                    : ($prices
                        ? $this->signed($result['price_diff'], 2).' × '.$this->qty($line->qty)
                        : $this->signedPct($result['price_diff_pct'])),
            ];
        }

        $preview = $invoice->exception_type?->isResolvable() === true ? $this->invoices->debitMemoPreview($invoice) : null;
        $variance = BigDecimal::zero();

        foreach ($results as $result) {
            if ($result['status'] !== MatchStatus::Ok && $result['status'] !== MatchStatus::NoReceipt) {
                $variance = $variance->plus($result['over_amount']);
            }
        }

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'supplier_invoice_no' => $invoice->supplier_invoice_no,
            'supplier' => $invoice->supplier->name ?? '—',
            'status' => $invoice->status->value,
            'status_label' => $invoice->status->label(),
            'exception_type' => $invoice->exception_type?->value,
            'match_mode' => $invoice->match_mode->shortLabel(),
            'rule' => $tolerance === null ? $invoice->match_mode->shortLabel() : sprintf(
                '%s, qty ±%s%%, price ±%s%% or %s',
                $invoice->match_mode->shortLabel(),
                Format::raw($tolerance['qty_pct']),
                Format::raw($tolerance['price_pct']),
                $prices ? '₱'.Format::money($tolerance['price_amount']) : 'the amount limit',
            ),
            'hold_reason' => $invoice->hold_reason,
            'resolution' => $invoice->resolution?->label(),
            'created_by' => $invoice->creator?->name,
            'rows' => $rows,
            'variance' => $prices ? Format::money($variance) : null,
            'debit_memo_total' => $prices && $preview !== null ? Format::money($preview['total']) : null,
            'can' => $this->abilities($invoice, $user),
        ];
    }

    /**
     * Props of the create / edit form: the invoice (edit) or the purchase orders it starts from (create).
     *
     * @param  list<int>  $orderIds
     * @return array<string, mixed>
     */
    public function form(?SupplierInvoice $invoice, array $orderIds): array
    {
        $prices = $this->showPrices();
        $companyId = Company::current()->id;
        $existing = [];

        if ($invoice !== null) {
            $invoice->loadMissing('lines.orderLine');

            foreach ($invoice->lines as $line) {
                $existing[$line->purchase_order_line_id] = $line;
                $orderIds[] = $line->orderLine->purchase_order_id ?? 0;
            }
        }

        $orders = PurchaseOrder::query()
            ->where('company_id', $companyId)
            ->whereIn('id', array_values(array_unique($orderIds)))
            ->with(['supplier', 'lines.item:id,sku,name', 'lines.uom:id,symbol'])
            ->orderBy('id')
            ->get();
        $leading = $orders->first();
        $supplier = $leading?->supplier;
        $orders = $orders->filter(fn (PurchaseOrder $order): bool => $order->supplier_id === $leading?->supplier_id && $order->currency === $leading->currency)->values();
        $lineIds = [];

        foreach ($orders as $order) {
            foreach ($order->lines as $orderLine) {
                $lineIds[] = $orderLine->id;
            }
        }

        $elsewhere = $this->invoices->invoicedElsewhere($lineIds, $invoice?->id);
        $lines = [];

        foreach ($orders as $order) {
            foreach ($order->lines as $orderLine) {
                $saved = $existing[$orderLine->id] ?? null;
                $other = BigDecimal::of($elsewhere[$orderLine->id] ?? '0');
                $basis = BigDecimal::of($supplier?->match_mode === MatchMode::TwoWay ? $orderLine->qty_ordered : $orderLine->netReceived());
                $open = $basis->minus($other);
                $default = $open->isNegative() ? BigDecimal::zero() : $open;

                if ($saved === null && $invoice !== null) {
                    $default = BigDecimal::zero();
                }

                $lines[] = [
                    'purchase_order_line_id' => $orderLine->id,
                    'order_id' => $order->id,
                    'order_number' => $order->number,
                    'line_no' => $orderLine->line_no,
                    'line_type' => $orderLine->line_type->value,
                    'label' => $this->lineLabel($orderLine),
                    'unit' => $orderLine->unitLabel(),
                    'qty_ordered' => $this->qty($orderLine->qty_ordered),
                    'qty_received' => $this->qty((string) $orderLine->netReceived()),
                    'qty_invoiced' => $this->qty((string) $other),
                    'po_price' => $prices ? Format::raw($orderLine->unit_price) : null,
                    'vat_type' => $orderLine->vat_type->value,
                    'ewt_rate' => $orderLine->ewt_rate === null ? '' : (string) Format::raw($orderLine->ewt_rate),
                    'qty' => (string) Format::raw($saved !== null ? $saved->qty : (string) $default),
                    'unit_price' => $saved !== null
                        ? (string) Format::raw($saved->unit_price)
                        : ($prices ? (string) Format::raw($orderLine->unit_price) : ''),
                ];
            }
        }

        $settings = PurchasingSetting::current();
        $first = $orders->first();

        return [
            'invoice' => $invoice === null ? null : [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'supplier_invoice_no' => $invoice->supplier_invoice_no,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'due_date' => $invoice->due_date->toDateString(),
                'fx_rate' => Format::raw($invoice->fx_rate),
                'notes' => $invoice->notes,
                'status' => $invoice->status->value,
            ],
            'supplier' => $supplier === null ? null : [
                'id' => $supplier->id,
                'name' => $supplier->name,
                'payment_terms_days' => $supplier->payment_terms_days,
                'match_mode' => $supplier->match_mode->shortLabel(),
            ],
            'currency' => $first->currency ?? 'PHP',
            'fx_rate' => $first === null ? '1' : Format::raw($first->fx_rate),
            'multiCurrency' => $settings->enabled(PurchasingFeature::MultiCurrency),
            'orders' => $orders->map(fn (PurchaseOrder $order): array => ['id' => $order->id, 'number' => $order->number])->all(),
            'lines' => $lines,
            'addableOrders' => $this->invoiceableOrders($supplier, array_values($orders->map(fn (PurchaseOrder $order): int => $order->id)->all())),
            'pickableOrders' => $supplier === null ? $this->invoiceableOrders(null, []) : [],
            'defaults' => ['invoice_date' => now()->toDateString()],
            'settings' => [
                'prices_include_vat' => $first->prices_include_vat ?? $settings->prices_include_vat,
                'ewt_enabled' => $settings->ewt_enabled,
            ],
            'canViewPrices' => $prices,
        ];
    }

    /** @return array<string, mixed> */
    public function debitMemo(DebitMemo $memo, bool $prices): array
    {
        $memo->loadMissing(['supplier', 'invoice', 'creator:id,name', 'poster:id,name']);

        return [
            'id' => $memo->id,
            'number' => $memo->number,
            'supplier' => $memo->supplier === null ? null : ['id' => $memo->supplier->id, 'name' => $memo->supplier->name, 'tin' => $memo->supplier->tin],
            'invoice' => $memo->invoice === null ? null : ['id' => $memo->invoice->id, 'number' => $memo->invoice->number, 'supplier_invoice_no' => $memo->invoice->supplier_invoice_no],
            'source' => $memo->vendor_return_id !== null ? 'Return to vendor' : 'Invoice over-billing',
            'currency' => $memo->currency,
            'fx_rate' => Format::raw($memo->fx_rate),
            'amount' => $this->money($memo->amount, $prices),
            'vat_amount' => $this->money($memo->vat_amount, $prices),
            'total' => $this->money($memo->total, $prices),
            'status' => $memo->status->value,
            'status_label' => $memo->status->label(),
            'reason' => $prices ? $memo->reason : $this->maskedReason($memo->reason),
            'created_by' => $memo->creator?->name,
            'created_at' => $memo->created_at?->toIso8601String(),
            'posted_by' => $memo->poster?->name,
            'posted_at' => $memo->posted_at?->toIso8601String(),
            'journal' => $prices ? $memo->journalEntries()->get()->map(fn (PurchaseJournalEntry $entry): array => $this->journalRow($entry))->all() : [],
        ];
    }

    /**
     * Purchase orders that may still be invoiced, optionally of one supplier and without some ids.
     *
     * @param  list<int>  $except
     * @return list<array{id: int, number: string, supplier: string, order_date: string}>
     */
    private function invoiceableOrders(?Supplier $supplier, array $except): array
    {
        return array_values(PurchaseOrder::query()
            ->where('company_id', Company::current()->id)
            ->whereIn('status', [PurchaseOrderStatus::Sent, PurchaseOrderStatus::PartiallyReceived, PurchaseOrderStatus::Received])
            ->when($supplier !== null, fn ($query) => $query->where('supplier_id', $supplier?->id))
            ->whereNotIn('id', $except)
            ->with('supplier:id,name')
            ->orderByDesc('order_date')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (PurchaseOrder $order): array => [
                'id' => $order->id,
                'number' => $order->number,
                'supplier' => $order->supplier->name ?? '—',
                'order_date' => $order->order_date->toDateString(),
            ])
            ->all());
    }

    /** @return array<string, mixed> */
    private function header(SupplierInvoice $invoice, bool $prices): array
    {
        $supplier = $invoice->supplier;

        return [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'supplier_invoice_no' => $invoice->supplier_invoice_no,
            'supplier' => $supplier === null ? null : [
                'id' => $supplier->id,
                'code' => $supplier->code,
                'name' => $supplier->name,
                'tin' => $supplier->tin,
            ],
            'invoice_date' => $invoice->invoice_date->toDateString(),
            'due_date' => $invoice->due_date->toDateString(),
            'currency' => $invoice->currency,
            'fx_rate' => Format::raw($invoice->fx_rate),
            'status' => $invoice->status->value,
            'status_label' => $invoice->status->label(),
            'match_mode' => $invoice->match_mode->shortLabel(),
            'exception_type' => $invoice->exception_type?->value,
            'exception_label' => $invoice->exception_type?->label(),
            'hold_reason' => $invoice->hold_reason,
            'resolution' => $invoice->resolution?->label(),
            'resolved_by' => $invoice->resolver?->name,
            'resolved_at' => $invoice->resolved_at?->toIso8601String(),
            'notes' => $invoice->notes,
            'created_by' => $invoice->creator?->name,
            'posted_by' => $invoice->poster?->name,
            'posted_at' => $invoice->posted_at?->toIso8601String(),
            'voided_by' => $invoice->voider?->name,
            'voided_at' => $invoice->voided_at?->toIso8601String(),
            'void_reason' => $invoice->void_reason,
            'orders' => $this->orderNumbers($invoice),
            'totals' => [
                'subtotal' => $this->money($invoice->subtotal, $prices),
                'vat' => $this->money($invoice->vat_amount, $prices),
                'total' => $this->money($invoice->total, $prices),
                'ewt' => $this->money($invoice->ewt_amount, $prices),
                'net_payable' => $this->money($invoice->net_payable, $prices),
                'total_php' => $invoice->currency === 'PHP' ? null : $this->money(BigDecimal::of($invoice->total)->multipliedBy($invoice->fx_rate)->toScale(4, RoundingMode::HalfUp), $prices),
            ],
        ];
    }

    /**
     * @param  LineResult|null  $result  live matching result while the invoice is open
     * @return array<string, mixed>
     */
    private function line(SupplierInvoice $invoice, SupplierInvoiceLine $line, ?array $result, bool $prices): array
    {
        $orderLine = $line->orderLine;
        $status = $result['status'] ?? $line->match_status;

        return [
            'id' => $line->id,
            'line_no' => $line->line_no,
            'order' => $orderLine?->order === null ? null : ['id' => $orderLine->order->id, 'number' => $orderLine->order->number],
            'label' => $orderLine === null ? '—' : $this->lineLabel($orderLine),
            'line_type' => $orderLine?->line_type->value,
            'unit' => $orderLine?->unitLabel() ?? '',
            'qty_ordered' => $orderLine === null ? '—' : $this->qty($orderLine->qty_ordered),
            'qty_received' => $orderLine === null ? '—' : $this->qty((string) $orderLine->netReceived()),
            'qty' => $this->qty($line->qty),
            'po_price' => $prices && $orderLine !== null ? $this->price($orderLine->unit_price) : null,
            'unit_price' => $prices ? $this->price($line->unit_price) : null,
            'amount' => $this->money($line->amount, $prices),
            'vat_type' => $line->vat_type->label(),
            'ewt' => $line->ewt_rate === null ? null : trim(($line->ewt_atc ?? '').' '.Format::raw($line->ewt_rate).'%'),
            'match_status' => $status?->value,
            'match_label' => $status === null ? null : ($status === MatchStatus::NoReceipt && $orderLine?->line_type === LineType::Service ? 'No acceptance' : $status->label()),
            'detail' => $result === null || $result['status'] === MatchStatus::Ok ? null : $this->detail($invoice, $line, $result, $prices),
            'billed' => $line->billed_qty === null ? null : 'billed '.$this->qty($line->billed_qty).($prices && $line->billed_unit_price !== null ? ' @ '.$this->price($line->billed_unit_price) : ''),
            'variance' => $this->money($line->variance_amount, $prices),
        ];
    }

    /**
     * One-line explanation of a failing line, e.g. "Glass bottle ₱8.75 vs PO ₱8.50 (+2.9%, limit 1%)".
     *
     * @param  LineResult  $result
     */
    private function detail(SupplierInvoice $invoice, SupplierInvoiceLine $line, array $result, bool $prices): string
    {
        $orderLine = $line->orderLine;
        $name = $orderLine === null ? 'Line' : ($orderLine->item->name ?? $orderLine->description);
        $unit = $orderLine?->unitLabel() ?? '';
        $unit = $unit === '' ? '' : ' '.$unit;
        $tolerance = $invoice->supplier?->effectiveTolerance(PurchasingSetting::current());

        return match ($result['status']) {
            MatchStatus::NoReceipt => $orderLine?->line_type === LineType::Service
                ? 'Service billed before anyone accepted it'
                : 'Billed before anything was received',
            MatchStatus::Qty => sprintf(
                'Billed %s%s, %s %s%s',
                $this->qty($result['qty_cumulative']),
                $unit,
                $invoice->match_mode === MatchMode::ThreeWay ? 'received' : 'ordered',
                $this->qty($result['basis']),
                $unit,
            ),
            MatchStatus::Price => sprintf(
                '%s%s (%s, limit %s%%)',
                $name,
                $prices && $orderLine !== null ? ' ₱'.$this->price($line->unit_price).' vs PO ₱'.$this->price($orderLine->unit_price) : ' price differs from the PO',
                $this->signedPct($result['price_diff_pct']),
                Format::raw($tolerance['price_pct'] ?? '0'),
            ),
            MatchStatus::Ok => '',
        };
    }

    /** @return list<array<string, mixed>> */
    private function journal(SupplierInvoice $invoice): array
    {
        return array_values($invoice->journalEntries()->get()->map(fn (PurchaseJournalEntry $entry): array => $this->journalRow($entry))->all());
    }

    /** @return array<string, mixed> */
    private function journalRow(PurchaseJournalEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'date' => $entry->entry_date->toDateString(),
            'debit' => $entry->debit_account,
            'credit' => $entry->credit_account,
            'amount' => Format::money($entry->amount),
            'memo' => $entry->memo,
        ];
    }

    /** A memo reason without prices: older over-billing reasons spelled out "qty @ price → qty @ price". */
    private function maskedReason(string $reason): string
    {
        return preg_replace('/[\d,.]+ @ [\d,.]+ → [\d,.]+ @ [\d,.]+/u', 'billed above the PO price or qty', $reason) ?? $reason;
    }

    /** @return array<string, bool|string|null> */
    private function abilities(SupplierInvoice $invoice, User $user): array
    {
        $create = $user->can('purchasing.orders.create');
        $post = $user->can('accounting.journals.post');
        $override = $user->can('purchasing.match.override');
        $decision = $invoice->status->needsDecision() && $invoice->exception_type !== null;
        $resolvable = $decision && $invoice->exception_type->isResolvable();
        $creator = $invoice->created_by === $user->id;

        return [
            'update' => $create && $invoice->status->isOpen() && $invoice->resolution !== InvoiceResolution::DebitMemo,
            'match' => $create && in_array($invoice->status, [SupplierInvoiceStatus::Draft, SupplierInvoiceStatus::Exception, SupplierInvoiceStatus::OnHold], true),
            'hold' => $create && in_array($invoice->status, [SupplierInvoiceStatus::Exception, SupplierInvoiceStatus::Matched], true),
            'request_credit_memo' => $create && $decision,
            'accept_difference' => $override && $resolvable && ! $creator,
            'accept_blocked' => ! $resolvable ? null : (! $override
                ? 'Needs purchasing.match.override.'
                : ($creator ? SupplierInvoiceService::SOD_MESSAGE : null)),
            'debit_memo' => $create && $resolvable,
            'post' => $post && $invoice->status === SupplierInvoiceStatus::Matched && ! $creator && $invoice->resolved_by !== $user->id,
            'cancel' => $create && $invoice->status->isOpen(),
            'void' => $post && $invoice->status === SupplierInvoiceStatus::Posted,
        ];
    }

    /** @return list<array{id: int, number: string}> */
    private function orderNumbers(SupplierInvoice $invoice): array
    {
        $invoice->loadMissing('lines.orderLine.order');
        $orders = [];

        foreach ($invoice->lines as $line) {
            $order = $line->orderLine?->order;

            if ($order !== null) {
                $orders[$order->id] = ['id' => $order->id, 'number' => $order->number];
            }
        }

        return array_values($orders);
    }

    private function lineLabel(PurchaseOrderLine $line): string
    {
        return $line->item === null ? $line->description : $line->item->sku.' '.$line->item->name;
    }

    private function money(BigDecimal|string $value, bool $prices): ?string
    {
        return $prices ? Format::money($value) : null;
    }

    private function qty(string $value): string
    {
        return Format::number($value, BigDecimal::of($value)->strippedOfTrailingZeros()->getScale() > 0 ? min(4, BigDecimal::of($value)->strippedOfTrailingZeros()->getScale()) : 0);
    }

    private function price(string $value): string
    {
        $scale = max(2, min(6, BigDecimal::of($value)->strippedOfTrailingZeros()->getScale()));

        return Format::number($value, $scale);
    }

    private function signed(string $value, int $decimals): string
    {
        $decimal = BigDecimal::of($value);

        return ($decimal->isNegative() ? '−' : '+').Format::number($decimal->abs(), max($decimals, min(6, $decimal->strippedOfTrailingZeros()->getScale())));
    }

    private function signedPct(?string $value): string
    {
        if ($value === null) {
            return 'PO price is zero';
        }

        $decimal = BigDecimal::of($value)->toScale(1, RoundingMode::HalfUp);

        return ($decimal->isNegative() ? '−' : '+').$decimal->abs().'%';
    }
}
