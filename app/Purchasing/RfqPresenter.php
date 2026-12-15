<?php

namespace App\Purchasing;

use App\Inventory\Enums\ItemType;
use App\Inventory\Format;
use App\Models\ActivityLog;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\PurchasingSetting;
use App\Models\Rfq;
use App\Models\RfqLine;
use App\Models\RfqQuote;
use App\Models\Supplier;
use App\Models\Uom;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RfqQuoteStatus;
use App\Purchasing\Enums\RfqStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Gate;

/**
 * Page props of the quotation screens. Unit prices and amounts are null without purchasing.prices.view.
 */
class RfqPresenter
{
    public function enabled(): bool
    {
        return PurchasingSetting::current()->enabled(PurchasingFeature::Rfq);
    }

    public function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    /** @return array<string, mixed> */
    public function row(Rfq $rfq): array
    {
        return [
            'id' => $rfq->id,
            'number' => $rfq->number,
            'status' => $rfq->status->value,
            'status_label' => $rfq->status->label(),
            'reply_by' => $rfq->reply_by?->toDateString(),
            'request' => $rfq->request === null ? null : ['id' => $rfq->request->id, 'number' => $rfq->request->number],
            'items' => $rfq->lines->map(fn (RfqLine $line): string => (string) ($line->item->sku ?? ''))->implode(', '),
            'suppliers' => $rfq->quotes->count(),
            'replied' => $rfq->quotes->whereIn('status', [RfqQuoteStatus::Replied, RfqQuoteStatus::Awarded, RfqQuoteStatus::Lost])->filter(fn (RfqQuote $quote): bool => $quote->replied_at !== null)->count(),
            'created_at' => $rfq->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function show(Rfq $rfq): array
    {
        $rfq->loadMissing(['request:id,number', 'lines.item:id,sku,name', 'lines.uom:id,symbol', 'quotes.supplier:id,code,name', 'quotes.lines', 'creator:id,name']);
        $prices = $this->showPrices();
        $manage = Gate::allows('purchasing.rfq.manage');
        $status = $rfq->status;
        $order = $rfq->awarded_quote_id === null ? null : PurchaseOrder::query()->where('rfq_quote_id', $rfq->awarded_quote_id)->first(['id', 'number']);

        return [
            'rfq' => [
                'id' => $rfq->id,
                'number' => $rfq->number,
                'status' => $status->value,
                'status_label' => $status->label(),
                'reply_by' => $rfq->reply_by?->toDateString(),
                'currency' => $rfq->currency,
                'notes' => $rfq->notes,
                'cancel_reason' => $rfq->cancel_reason,
                'created_by' => $rfq->creator?->name,
                'sent_at' => $rfq->sent_at?->toIso8601String(),
                'closed_at' => $rfq->closed_at?->toIso8601String(),
                'awarded_at' => $rfq->awarded_at?->toIso8601String(),
                'request' => $rfq->request === null ? null : ['id' => $rfq->request->id, 'number' => $rfq->request->number],
                'order' => $order === null ? null : ['id' => $order->id, 'number' => $order->number],
                'lines' => $rfq->lines->map(fn (RfqLine $line): array => $this->line($line))->values()->all(),
                'quotes' => $rfq->quotes->map(fn (RfqQuote $quote): array => [
                    'id' => $quote->id,
                    'supplier' => $quote->supplier === null ? null : ['id' => $quote->supplier->id, 'code' => $quote->supplier->code, 'name' => $quote->supplier->name],
                    'status' => $quote->status->value,
                    'status_label' => $quote->status->label(),
                    'currency' => $quote->currency,
                    'fx_rate' => Format::raw($quote->fx_rate),
                    'lead_time_days' => $quote->lead_time_days,
                    'payment_terms_days' => $quote->payment_terms_days,
                    'valid_until' => $quote->valid_until?->toDateString(),
                    'notes' => $quote->notes,
                    'replied_at' => $quote->replied_at?->toIso8601String(),
                    'lines' => $quote->lines->map(fn ($row): array => [
                        'rfq_line_id' => $row->rfq_line_id,
                        'unit_price' => $prices ? Format::raw($row->unit_price) : null,
                        'min_qty' => Format::raw($row->min_qty),
                    ])->values()->all(),
                ])->values()->all(),
            ],
            'can' => [
                'edit' => $manage && $status === RfqStatus::Draft,
                'send' => $manage && $status === RfqStatus::Draft,
                'reply' => $manage && $status === RfqStatus::Sent,
                'close' => $manage && $status === RfqStatus::Sent,
                'award' => $manage && in_array($status, [RfqStatus::Sent, RfqStatus::Closed], true),
                'cancel' => $manage && $status->isCancellable(),
                'view_prices' => $prices,
                'multi_currency' => PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency),
            ],
            'activity' => $this->activity($rfq),
        ];
    }

    /**
     * Side-by-side replies in pesos (unit price × rate), the lowest price per line and the shortest lead time marked.
     *
     * @return array<string, mixed>
     */
    public function compare(Rfq $rfq): array
    {
        $rfq->loadMissing(['lines.item:id,sku,name', 'lines.uom:id,symbol', 'quotes.supplier:id,name', 'quotes.lines']);
        $prices = $this->showPrices();
        $today = now()->toDateString();
        $quotes = $rfq->quotes->filter(fn (RfqQuote $quote): bool => $quote->replied_at !== null && $quote->status !== RfqQuoteStatus::Declined)->values();
        $php = [];

        foreach ($quotes as $quote) {
            foreach ($quote->lines as $row) {
                $php[$row->rfq_line_id][$quote->id] = $row->unit_price === null ? null : BigDecimal::of($row->unit_price)->multipliedBy($quote->fx_rate)->toScale(6, RoundingMode::HalfUp);
            }
        }

        $lines = [];
        $totals = [];
        $complete = [];

        foreach ($rfq->lines as $line) {
            $linePrices = array_filter($php[$line->id] ?? [], fn (?BigDecimal $price): bool => $price !== null);
            $lowest = $linePrices === [] ? null : array_reduce($linePrices, fn (?BigDecimal $carry, BigDecimal $price): BigDecimal => $carry === null || $price->isLessThan($carry) ? $price : $carry);
            $cells = [];

            foreach ($quotes as $quote) {
                $row = $quote->lines->firstWhere('rfq_line_id', $line->id);
                $price = $php[$line->id][$quote->id] ?? null;
                $total = $price === null ? null : $price->multipliedBy($line->qty)->toScale(2, RoundingMode::HalfUp);

                if ($price === null) {
                    $complete[$quote->id] = false;
                } else {
                    $totals[$quote->id] = ($totals[$quote->id] ?? BigDecimal::zero())->plus($total);
                    $complete[$quote->id] ??= true;
                }

                $cells[] = [
                    'quote_id' => $quote->id,
                    'unit_price' => $prices && $row?->unit_price !== null ? Format::number($row->unit_price, 2).' '.$quote->currency : null,
                    'php_unit_price' => $prices && $price !== null ? Format::number($price, 2) : null,
                    'total' => $prices && $total !== null ? Format::money($total) : null,
                    'quoted' => $price !== null,
                    'best' => $prices && $price !== null && $lowest !== null && $price->isEqualTo($lowest),
                    'min_qty' => Format::raw($row?->min_qty),
                    'above_need' => $row?->min_qty !== null && BigDecimal::of($row->min_qty)->isGreaterThan($line->qty),
                ];
            }

            $lines[] = [...$this->line($line), 'cells' => $cells];
        }

        $leads = $quotes->pluck('lead_time_days')->filter(fn ($days): bool => $days !== null);
        $shortest = $leads->isEmpty() ? null : $leads->min();
        $manage = Gate::allows('purchasing.rfq.manage');
        $awardable = $manage && in_array($rfq->status, [RfqStatus::Sent, RfqStatus::Closed], true);

        return [
            'rfq' => [
                'id' => $rfq->id,
                'number' => $rfq->number,
                'status' => $rfq->status->value,
                'status_label' => $rfq->status->label(),
                'awarded_quote_id' => $rfq->awarded_quote_id,
                'invited' => $rfq->quotes->count(),
            ],
            'lines' => $lines,
            'quotes' => $quotes->map(fn (RfqQuote $quote): array => [
                'id' => $quote->id,
                'supplier' => $quote->supplier->name ?? '',
                'status' => $quote->status->value,
                'status_label' => $quote->status->label(),
                'currency' => $quote->currency,
                'fx_rate' => Format::raw($quote->fx_rate),
                'lead_time_days' => $quote->lead_time_days,
                'best_lead_time' => $shortest !== null && $quote->lead_time_days === $shortest,
                'payment_terms_days' => $quote->payment_terms_days,
                'valid_until' => $quote->valid_until?->toDateString(),
                'expired' => $quote->valid_until !== null && $quote->valid_until->toDateString() < $today,
                'total' => $prices && isset($totals[$quote->id]) ? Format::money($totals[$quote->id]) : null,
                'complete' => $complete[$quote->id] ?? false,
                'can_award' => $awardable && Gate::allows('purchasing.orders.create') && $quote->status === RfqQuoteStatus::Replied && ($complete[$quote->id] ?? false) && ($quote->valid_until === null || $quote->valid_until->toDateString() >= $today),
            ])->values()->all(),
            'can' => ['view_prices' => $prices],
        ];
    }

    /**
     * Rows of the comparison as CSV lines (header first); the price columns are left out without prices.view.
     *
     * @return list<list<string>>
     */
    public function csv(Rfq $rfq): array
    {
        $data = $this->compare($rfq);
        $prices = $data['can']['view_prices'];
        $rows = [['RFQ', 'Item', 'Qty', 'Unit', 'Supplier', 'Status', 'Lead time (days)', 'Payment terms (days)', 'Valid until', ...($prices ? ['Currency', 'Rate', 'Unit price', 'Unit price (PHP)', 'Total (PHP)'] : [])]];

        foreach ($data['lines'] as $line) {
            foreach ($data['quotes'] as $index => $quote) {
                $cell = $line['cells'][$index];
                $rows[] = [
                    $rfq->number, $line['item'], $line['qty'], $line['uom'], $quote['supplier'], $quote['status_label'],
                    (string) ($quote['lead_time_days'] ?? ''), (string) ($quote['payment_terms_days'] ?? ''), (string) ($quote['valid_until'] ?? ''),
                    ...($prices ? [$quote['currency'], (string) $quote['fx_rate'], (string) ($cell['unit_price'] ?? ''), (string) ($cell['php_unit_price'] ?? ''), (string) ($cell['total'] ?? '')] : []),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param  array{request: array{id: int, number: string}, lines: list<array<string, mixed>>}|null  $prefill
     * @return array<string, mixed>
     */
    public function form(?Rfq $rfq, ?array $prefill): array
    {
        $companyId = Company::current()->id;
        $rfq?->loadMissing(['lines', 'quotes']);
        $uoms = Uom::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('symbol')->get();

        return [
            'rfq' => $rfq === null ? null : [
                'id' => $rfq->id,
                'number' => $rfq->number,
                'request_id' => $rfq->request_id,
                'reply_by' => $rfq->reply_by?->toDateString(),
                'currency' => $rfq->currency,
                'notes' => $rfq->notes,
                'supplier_ids' => $rfq->quotes->pluck('supplier_id')->all(),
                'lines' => $rfq->lines->map(fn (RfqLine $line): array => [
                    'request_line_id' => $line->request_line_id,
                    'item_id' => $line->item_id,
                    'description' => $line->description,
                    'qty' => Format::raw($line->qty),
                    'uom_id' => $line->uom_id,
                ])->values()->all(),
            ],
            'prefill' => $prefill,
            'requests' => $this->openRequests(),
            'options' => [
                'suppliers' => Supplier::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('name')->get(['id', 'code', 'name'])->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'code' => $supplier->code, 'name' => $supplier->name])->all(),
                'items' => Item::query()->with(['baseUom', 'conversions'])->where('company_id', $companyId)->where('status', 'active')->where('is_purchasable', true)->where('type', ItemType::Stockable)->orderBy('sku')->get()->map(fn (Item $item): array => [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'default_uom_id' => $item->purchase_uom_id ?? $item->base_uom_id,
                    'uoms' => $uoms
                        ->filter(fn (Uom $uom): bool => $uom->category_id === $item->baseUom?->category_id || $item->conversions->contains('uom_id', $uom->id))
                        ->map(fn (Uom $uom): array => ['id' => $uom->id, 'symbol' => $uom->symbol])->values()->all(),
                ])->values()->all(),
                'currencies' => ['PHP', 'USD', 'EUR', 'JPY', 'CNY', 'SGD', 'AUD'],
                'multi_currency' => PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency),
            ],
        ];
    }

    /** @return list<array{id: int, number: string}> approved requests the form can start from */
    public function openRequests(): array
    {
        return array_values(PurchaseRequest::query()
            ->where('company_id', Company::current()->id)
            ->where('status', 'approved')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'number'])
            ->map(fn (PurchaseRequest $request): array => ['id' => $request->id, 'number' => $request->number])
            ->all());
    }

    /** @return array<string, mixed> */
    private function line(RfqLine $line): array
    {
        return [
            'id' => $line->id,
            'item' => ($line->item->sku ?? '').' '.($line->item->name ?? ''),
            'description' => $line->description,
            'qty' => Format::raw($line->qty),
            'uom' => $line->uom->symbol ?? '',
        ];
    }

    /** @return list<array{at: string|null, user: string, description: string}> */
    private function activity(Rfq $rfq): array
    {
        return array_values(ActivityLog::query()
            ->generalEvents()
            ->with('user:id,name')
            ->where('subject_type', $rfq->getMorphClass())
            ->where('subject_id', $rfq->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (ActivityLog $entry): array => [
                'at' => $entry->created_at?->toIso8601String(),
                'user' => $entry->user->name ?? 'System',
                'description' => $entry->description,
            ])->all());
    }
}
