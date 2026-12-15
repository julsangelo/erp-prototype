<?php

namespace App\Purchasing;

use App\Inventory\Enums\ItemType;
use App\Inventory\Format;
use App\Models\ActivityLog;
use App\Models\BlanketAgreement;
use App\Models\BlanketAgreementLine;
use App\Models\Company;
use App\Models\Item;
use App\Models\PurchaseOrderLine;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\Uom;
use App\Purchasing\Enums\BlanketAgreementStatus;
use App\Purchasing\Enums\PurchasingFeature;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Gate;

/**
 * Page props of the blanket agreement screens. Unit prices are null without purchasing.prices.view.
 */
class BlanketAgreementPresenter
{
    public function enabled(): bool
    {
        return PurchasingSetting::current()->enabled(PurchasingFeature::BlanketAgreements);
    }

    public function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    /** @return array<string, mixed> */
    public function row(BlanketAgreement $agreement): array
    {
        return [
            'id' => $agreement->id,
            'number' => $agreement->number,
            'status' => $agreement->status->value,
            'status_label' => $agreement->status->label(),
            'supplier' => $agreement->supplier?->name,
            'valid_from' => $agreement->valid_from->toDateString(),
            'valid_to' => $agreement->valid_to->toDateString(),
            'items' => $agreement->lines->map(fn (BlanketAgreementLine $line): string => (string) ($line->item->sku ?? ''))->implode(', '),
            'called_off_pct' => $this->calledOffPct($agreement),
        ];
    }

    /** @return array<string, mixed> */
    public function show(BlanketAgreement $agreement): array
    {
        $agreement->loadMissing(['supplier:id,code,name', 'lines.item:id,sku,name', 'lines.uom:id,symbol']);
        $prices = $this->showPrices();
        $manage = Gate::allows('purchasing.agreements.manage');
        $status = $agreement->status;
        $lineIds = $agreement->lines->pluck('id')->all();

        $callOffs = PurchaseOrderLine::query()
            ->with(['order:id,number,order_date,expected_date,status', 'item:id,sku', 'uom:id,symbol'])
            ->whereIn('agreement_line_id', $lineIds)
            ->orderByDesc('id')
            ->get();

        return [
            'agreement' => [
                'id' => $agreement->id,
                'number' => $agreement->number,
                'status' => $status->value,
                'status_label' => $status->label(),
                'supplier' => $agreement->supplier === null ? null : ['id' => $agreement->supplier->id, 'code' => $agreement->supplier->code, 'name' => $agreement->supplier->name],
                'valid_from' => $agreement->valid_from->toDateString(),
                'valid_to' => $agreement->valid_to->toDateString(),
                'currency' => $agreement->currency,
                'notes' => $agreement->notes,
                'close_reason' => $agreement->close_reason,
                'activated_at' => $agreement->activated_at?->toIso8601String(),
                'closed_at' => $agreement->closed_at?->toIso8601String(),
                'lines' => $agreement->lines->map(fn (BlanketAgreementLine $line): array => [
                    'id' => $line->id,
                    'item' => ($line->item->sku ?? '').' '.($line->item->name ?? ''),
                    'uom' => $line->uom->symbol ?? '',
                    'qty_agreed' => Format::raw($line->qty_agreed),
                    'qty_called_off' => Format::raw($line->qty_called_off),
                    'remaining' => Format::raw($line->remaining()),
                    'unit_price' => $prices ? Format::raw($line->unit_price) : null,
                    'min_call_off_qty' => Format::raw($line->min_call_off_qty),
                    'overrun_pct' => Format::raw($line->overrun_pct),
                ])->values()->all(),
                'call_offs' => $callOffs->map(fn (PurchaseOrderLine $line): array => [
                    'order_id' => $line->purchase_order_id,
                    'order_number' => $line->order->number ?? '',
                    'order_date' => $line->order?->order_date->toDateString(),
                    'expected_date' => ($line->expected_date ?? $line->order?->expected_date)?->toDateString(),
                    'item' => $line->item->sku ?? '',
                    'qty' => Format::raw($line->qty_ordered),
                    'uom' => $line->uom->symbol ?? '',
                    'status_label' => $line->order?->status->label(),
                ])->values()->all(),
            ],
            'can' => [
                'edit' => $manage && $status === BlanketAgreementStatus::Draft,
                'activate' => $manage && $status === BlanketAgreementStatus::Draft,
                'close' => $manage && $status === BlanketAgreementStatus::Active,
                'view_prices' => $prices,
            ],
            'activity' => array_values(ActivityLog::query()
                ->generalEvents()
                ->with('user:id,name')
                ->where('subject_type', $agreement->getMorphClass())
                ->where('subject_id', $agreement->id)
                ->orderByDesc('id')
                ->limit(50)
                ->get()
                ->map(fn (ActivityLog $entry): array => [
                    'at' => $entry->created_at?->toIso8601String(),
                    'user' => $entry->user->name ?? 'System',
                    'description' => $entry->description,
                ])->all()),
        ];
    }

    /** @return array<string, mixed> */
    public function form(?BlanketAgreement $agreement): array
    {
        $companyId = Company::current()->id;
        $agreement?->loadMissing('lines');
        $uoms = Uom::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('symbol')->get();

        return [
            'agreement' => $agreement === null ? null : [
                'id' => $agreement->id,
                'number' => $agreement->number,
                'supplier_id' => $agreement->supplier_id,
                'valid_from' => $agreement->valid_from->toDateString(),
                'valid_to' => $agreement->valid_to->toDateString(),
                'currency' => $agreement->currency,
                'notes' => $agreement->notes,
                'lines' => $agreement->lines->map(fn (BlanketAgreementLine $line): array => [
                    'item_id' => $line->item_id,
                    'uom_id' => $line->uom_id,
                    'qty_agreed' => Format::raw($line->qty_agreed),
                    'unit_price' => Format::raw($line->unit_price),
                    'min_call_off_qty' => Format::raw($line->min_call_off_qty),
                    'overrun_pct' => Format::raw($line->overrun_pct),
                ])->values()->all(),
            ],
            'options' => [
                'suppliers' => Supplier::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('name')->get(['id', 'code', 'name', 'currency'])->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'code' => $supplier->code, 'name' => $supplier->name, 'currency' => $supplier->currency])->all(),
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

    /**
     * Active, in-date agreement lines offered on the purchase order form (empty when the feature is off).
     * Unit prices are null without purchasing.prices.view; the server forces the agreement price anyway.
     *
     * @return list<array<string, mixed>>
     */
    public function callOffOptions(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $today = now()->toDateString();
        $prices = $this->showPrices();

        return array_values(BlanketAgreementLine::query()
            ->with('agreement')
            ->whereHas('agreement', fn ($query) => $query
                ->where('company_id', Company::current()->id)
                ->where('status', BlanketAgreementStatus::Active)
                ->whereDate('valid_from', '<=', $today)
                ->whereDate('valid_to', '>=', $today))
            ->orderBy('id')
            ->get()
            ->map(fn (BlanketAgreementLine $line): array => [
                'id' => $line->id,
                'agreement_id' => $line->agreement_id,
                'number' => $line->agreement->number ?? '',
                'supplier_id' => $line->agreement->supplier_id ?? 0,
                'currency' => $line->agreement->currency ?? 'PHP',
                'item_id' => $line->item_id,
                'uom_id' => $line->uom_id,
                'unit_price' => $prices ? Format::raw($line->unit_price) : null,
                'min_call_off_qty' => Format::raw($line->min_call_off_qty),
                'remaining' => Format::raw($line->remaining()),
            ])->all());
    }

    private function calledOffPct(BlanketAgreement $agreement): string
    {
        $agreed = $agreement->lines->reduce(fn (BigDecimal $sum, BlanketAgreementLine $line): BigDecimal => $sum->plus($line->qty_agreed), BigDecimal::zero());
        $called = $agreement->lines->reduce(fn (BigDecimal $sum, BlanketAgreementLine $line): BigDecimal => $sum->plus($line->qty_called_off), BigDecimal::zero());

        return $agreed->isZero() ? '0' : (string) $called->multipliedBy(100)->dividedBy($agreed, 0, RoundingMode::HalfUp);
    }
}
