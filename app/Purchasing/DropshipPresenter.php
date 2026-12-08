<?php

namespace App\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Format;
use App\Models\DropshipConfirmation;
use App\Models\InventorySetting;
use App\Models\PurchaseOrder;
use App\Models\StockDocumentLine;
use App\Models\VendorReturnLine;
use App\Purchasing\Enums\VendorReturnStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Props of the drop-ship screens: the confirm delivery form, the drop-ship part of the purchase order page and
 * the "Drop-ship deliveries not yet billed" list. Amounts are null without purchasing.prices.view.
 */
class DropshipPresenter
{
    public function __construct(
        private readonly DropshipService $dropship,
        private readonly ReceiptPricing $pricing,
    ) {}

    public function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    /** May the current user confirm deliveries (create and post the DS document)? */
    public function canConfirm(): bool
    {
        return Gate::allows('inventory.documents.create') && Gate::allows('inventory.documents.post');
    }

    /**
     * Drop-ship part of the purchase order page; null for other orders and while the feature is off.
     *
     * @return array{can_confirm: bool, confirmations: list<array<string, mixed>>}|null
     */
    public function forOrder(PurchaseOrder $order): ?array
    {
        if (! $order->is_dropship || ! $this->dropship->enabled()) {
            return null;
        }

        $confirmations = DropshipConfirmation::query()
            ->with(['document', 'creator:id,name', 'biller:id,name'])
            ->where('purchase_order_id', $order->id)
            ->orderBy('id')
            ->get();
        $lines = $this->documentLines($confirmations);

        return [
            'can_confirm' => $this->canConfirm() && $this->dropship->refusal($order) === null,
            'confirmations' => array_values($confirmations->map(fn (DropshipConfirmation $confirmation): array => [
                ...$this->base($confirmation, $lines[(int) $confirmation->stock_document_id] ?? collect()),
                'confirmed_by' => $confirmation->creator?->name,
            ])->all()),
        ];
    }

    /** @return array<string, mixed> */
    public function confirm(PurchaseOrder $order): array
    {
        $order->loadMissing('supplier');
        $prices = $this->showPrices();

        return [
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'status_label' => $order->status->label(),
                'supplier_name' => $order->supplier?->name,
                'customer_name' => $order->dropship_customer_name,
                'customer_ref' => $order->dropship_customer_ref,
                'address' => $order->dropship_address,
            ],
            'lines' => array_map(function ($line) use ($order, $prices): array {
                $item = $line->item;

                return [
                    'id' => $line->id,
                    'line_no' => $line->line_no,
                    'item_label' => $item === null ? $line->description : $item->sku.' '.$item->name,
                    'lot_tracked' => $item?->isLotTracked() ?? false,
                    'ordered' => Format::raw($line->qty_ordered),
                    'delivered' => Format::raw($line->qty_received),
                    'open' => Format::raw(BigDecimal::of($line->qty_ordered)->minus($line->qty_received)),
                    'unit' => $line->unitLabel(),
                    'unit_cost' => $prices ? Format::cost($this->pricing->netUnitPrice($order, $line)) : null,
                ];
            }, $this->dropship->openLines($order)),
            'defaults' => ['delivered_on' => now()->toDateString()],
            'tolerancePct' => Format::raw(InventorySetting::current()->over_receipt_tolerance_pct),
            'idempotencyKey' => (string) Str::uuid(),
            'can' => ['view_prices' => $prices],
        ];
    }

    /**
     * Posted, unreversed delivery confirmations, open (not yet billed) or billed.
     *
     * @return Builder<DropshipConfirmation>
     */
    public function listQuery(int $companyId, bool $billed): Builder
    {
        return DropshipConfirmation::query()
            ->where('company_id', $companyId)
            ->when($billed, fn (Builder $query) => $query->whereNotNull('billed_at'), fn (Builder $query) => $query->whereNull('billed_at'))
            ->whereHas('document', fn (Builder $query) => $query->where('status', DocumentStatus::Posted)->whereNull('reversed_by_id'))
            ->with(['order:id,number,dropship_customer_name,dropship_customer_ref', 'document', 'creator:id,name', 'biller:id,name']);
    }

    /**
     * Rows of the not-yet-billed list.
     *
     * @param  Collection<int, DropshipConfirmation>  $confirmations
     * @return list<array<string, mixed>>
     */
    public function rows(Collection $confirmations, bool $prices, ?int $userId): array
    {
        $lines = $this->documentLines($confirmations);

        return array_values($confirmations->map(function (DropshipConfirmation $confirmation) use ($lines, $prices, $userId): array {
            $row = $this->base($confirmation, $lines[(int) $confirmation->stock_document_id] ?? collect(), $prices);

            return [
                ...$row,
                'order' => $confirmation->order === null ? null : ['id' => $confirmation->order->id, 'number' => $confirmation->order->number],
                'customer' => $confirmation->order?->dropship_customer_name,
                'customer_ref' => $confirmation->order?->dropship_customer_ref,
                'confirmed_by' => $confirmation->creator?->name,
                // Separation of duties: the person who confirmed the delivery does not mark it billed.
                'own' => $userId !== null && $confirmation->created_by === $userId,
            ];
        })->all());
    }

    /**
     * Drop-ship clearing still open for a confirmation, in pesos (4 dp): delivered value less customer returns
     * already shipped back to the supplier (their DS return credits the clearing account).
     *
     * @param  Collection<int, StockDocumentLine>  $lines
     * @return array{delivered: BigDecimal, returned: BigDecimal}
     */
    public function clearing(Collection $lines): array
    {
        $delivered = BigDecimal::zero();

        foreach ($lines as $line) {
            $delivered = $delivered->plus(BigDecimal::of($line->qty)->multipliedBy($line->unit_cost ?? '0')->toScale(4, RoundingMode::HalfUp));
        }

        $returned = BigDecimal::zero();
        $returns = $lines->isEmpty() ? collect() : VendorReturnLine::query()
            ->join('vendor_returns', 'vendor_returns.id', '=', 'vendor_return_lines.vendor_return_id')
            ->whereIn('vendor_return_lines.stock_document_line_id', $lines->pluck('id')->all())
            ->whereIn('vendor_returns.status', [VendorReturnStatus::Shipped->value, VendorReturnStatus::Settled->value])
            ->get(['vendor_return_lines.qty', 'vendor_return_lines.unit_cost']);

        foreach ($returns as $return) {
            $returned = $returned->plus(BigDecimal::of($return->qty)->multipliedBy($return->unit_cost)->toScale(4, RoundingMode::HalfUp));
        }

        return ['delivered' => $delivered, 'returned' => $returned];
    }

    /**
     * DS document lines per document id.
     *
     * @param  Collection<int, DropshipConfirmation>  $confirmations
     * @return array<int, Collection<int, StockDocumentLine>>
     */
    private function documentLines(Collection $confirmations): array
    {
        $ids = $confirmations->pluck('stock_document_id')->filter()->unique()->values()->all();
        $grouped = [];

        if ($ids === []) {
            return [];
        }

        $lines = StockDocumentLine::query()
            ->with(['item:id,sku,name', 'uom:id,symbol', 'lot:id,lot_no'])
            ->whereIn('document_id', $ids)
            ->orderBy('line_no')
            ->get();

        foreach ($lines as $line) {
            $grouped[$line->document_id] ??= collect();
            $grouped[$line->document_id]->push($line);
        }

        return $grouped;
    }

    /**
     * @param  Collection<int, StockDocumentLine>  $lines
     * @return array<string, mixed>
     */
    private function base(DropshipConfirmation $confirmation, Collection $lines, ?bool $prices = null): array
    {
        $prices ??= $this->showPrices();
        $document = $confirmation->document;
        $clearing = $this->clearing($lines);

        return [
            'id' => $confirmation->id,
            'document' => $document === null ? null : [
                'id' => $document->id,
                'number' => $document->number,
                'status_label' => $document->status->label(),
                'reversed' => $document->reversed_by_id !== null,
            ],
            'delivered_on' => $confirmation->delivered_on->toDateString(),
            'received_by_name' => $confirmation->received_by_name,
            'supplier_dr_no' => $confirmation->supplier_dr_no,
            'has_photo' => $confirmation->attachment_path !== null,
            'items' => array_values($lines->map(fn (StockDocumentLine $line): array => [
                'item' => $line->item === null ? '—' : $line->item->sku.' '.$line->item->name,
                'qty' => Format::raw($line->qty),
                'unit' => $line->uom->symbol ?? '',
                'lot_no' => $line->lot->lot_no ?? $line->lot_no,
            ])->all()),
            'amount' => $prices ? Format::money($clearing['delivered']) : null,
            'returned' => $prices && $clearing['returned']->isPositive() ? Format::money($clearing['returned']) : null,
            'clearing' => $prices ? Format::money($clearing['delivered']->minus($clearing['returned'])) : null,
            'billed' => $confirmation->billed_at === null ? null : [
                'at' => $confirmation->billed_at->toIso8601String(),
                'by' => $confirmation->biller?->name,
                'reference' => $confirmation->billed_reference,
            ],
        ];
    }
}
