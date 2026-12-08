<?php

namespace App\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Format;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseReceipt;
use App\Models\PurchasingSetting;
use App\Models\ReceiptApproval;
use App\Models\ServiceAcceptance;
use App\Models\StockDocument;
use App\Models\Uom;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchasingFeature;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Receiving props: the receive-goods screen, and the receiving part of the purchase order page
 * (document chain, delivery confirmations, acceptances, receiving buttons).
 */
class ReceivingPresenter
{
    public function __construct(
        private readonly PurchaseOrderProgress $progress,
        private readonly ReceiptPricing $pricing,
        private readonly ReceiptApprovalService $receiptApprovals,
    ) {}

    /** Why the receive-goods screen cannot open for this order, or null when it can. */
    public function receiveRefusal(PurchaseOrder $order): ?string
    {
        if (! PurchasingSetting::current()->enabled(PurchasingFeature::StockLines)) {
            return 'Stock lines are switched off in the purchasing settings.';
        }

        if ($order->is_dropship) {
            return "{$order->number} is a drop-ship order: the supplier delivers to the customer. Use Confirm delivery instead.";
        }

        if (! $this->progress->isReceivable($order)) {
            return "A {$order->status->label()} purchase order cannot be received against.";
        }

        if ($this->openLines($order, [LineType::Stock]) === []) {
            return 'Every stock line of this order is fully received.';
        }

        return null;
    }

    /** @return array<string, mixed> */
    public function receive(PurchaseOrder $order): array
    {
        $order->loadMissing('supplier');
        $prices = Gate::allows('purchasing.prices.view');
        $companyId = $order->company_id;
        $uoms = Uom::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('symbol')->get();
        $locations = Location::query()
            ->where('company_id', $companyId)
            ->where('type', LocationType::Internal)
            ->where('status', 'active')
            ->orderBy('code')
            ->get();
        $defaultLocation = $order->ship_to_location_id
            ?? $locations->first(fn (Location $location): bool => str_ends_with($location->code, '/RCV'))->id
            ?? $locations->first()?->id;

        $lines = [];

        foreach ($this->openLines($order, [LineType::Stock]) as $line) {
            $item = Item::query()->with(['baseUom', 'conversions'])->find($line->item_id);

            if ($item === null) {
                continue;
            }

            $lines[] = [
                'id' => $line->id,
                'line_no' => $line->line_no,
                'item_id' => $item->id,
                'item_label' => $item->sku.' '.$item->name,
                'tracking' => $item->tracking->value,
                'has_expiry' => (bool) $item->has_expiry,
                'ordered' => $this->qty($line->qty_ordered),
                'received' => $this->qty($line->qty_received),
                'open' => Format::raw(BigDecimal::of($line->qty_ordered)->minus($line->qty_received)),
                'uom_id' => $line->uom_id ?? $item->base_uom_id,
                'unit' => $line->unitLabel(),
                'uoms' => $uoms
                    ->filter(fn (Uom $uom): bool => $uom->category_id === $item->baseUom?->category_id || $item->conversions->contains('uom_id', $uom->id) || $uom->id === $line->uom_id)
                    ->map(fn (Uom $uom): array => ['id' => $uom->id, 'symbol' => $uom->symbol])
                    ->values()->all(),
                'deliver_to_location_id' => $line->deliver_to_location_id,
                'unit_cost' => $prices ? Format::cost($this->pricing->netUnitPrice($order, $line)) : null,
            ];
        }

        return [
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'status_label' => $order->status->label(),
                'supplier_name' => $order->supplier?->name,
                'currency' => $order->currency,
                'fx_rate' => Format::raw($order->fx_rate),
            ],
            'lines' => $lines,
            'locations' => $locations->map(fn (Location $location): array => ['id' => $location->id, 'label' => $location->code.' · '.$location->name])->values()->all(),
            'defaults' => [
                'posting_date' => now()->toDateString(),
                'location_id' => $defaultLocation,
            ],
            'tolerancePct' => Format::raw(InventorySetting::current()->over_receipt_tolerance_pct),
            'idempotencyKey' => (string) Str::uuid(),
            'can' => [
                'post' => Gate::allows('inventory.documents.post'),
                'view_prices' => $prices,
            ],
        ];
    }

    /**
     * Receiving part of the purchase order page.
     *
     * @return array<string, mixed>
     */
    public function forOrder(PurchaseOrder $order): array
    {
        $settings = PurchasingSetting::current();
        $receivable = $this->progress->isReceivable($order);
        $create = Gate::allows('inventory.documents.create');
        $openOther = $this->openLines($order, [LineType::NonStock, LineType::Asset]);
        $openServices = $this->openLines($order, [LineType::Service]);
        $acceptedPct = $this->acceptedPct($order);

        return [
            'receipts' => $this->receipts($order),
            'deliveries' => $this->deliveries($order),
            'acceptances' => $this->acceptances($order),
            'closed' => $order->closed_at === null ? null : [
                'at' => $order->closed_at->toIso8601String(),
                'by' => $order->closer?->name,
                'reason' => $order->close_reason,
            ],
            'tolerance_pct' => Format::raw(InventorySetting::current()->over_receipt_tolerance_pct),
            'delivery_lines' => array_map(fn (PurchaseOrderLine $line): array => [
                'id' => $line->id,
                'label' => "{$line->line_no}. {$line->description}",
                'line_type' => $line->line_type->value,
                'open' => Format::raw(BigDecimal::of($line->qty_ordered)->minus($line->qty_received)),
                'unit' => $line->unitLabel(),
            ], $openOther),
            'service_lines' => array_map(fn (PurchaseOrderLine $line): array => [
                'id' => $line->id,
                'label' => "{$line->line_no}. {$line->description}",
                'accepted_pct' => Format::raw($acceptedPct[$line->id] ?? '0'),
            ], $openServices),
            'dropship' => app(DropshipPresenter::class)->forOrder($order),
            'can' => [
                'receive' => $create && $receivable && ! $order->is_dropship && $settings->enabled(PurchasingFeature::StockLines) && $this->openLines($order, [LineType::Stock]) !== [],
                'confirm_delivery' => $create && $receivable && $openOther !== [],
                'accept_service' => $create && $receivable && $openServices !== [],
                'close' => Gate::allows('purchasing.orders.create') && in_array($order->status, ReceivingService::CLOSABLE, true) && $order->pending_revision === null,
            ],
        ];
    }

    /**
     * Cumulative accepted % per service line.
     *
     * @return array<int, string>
     */
    public function acceptedPct(PurchaseOrder $order): array
    {
        /** @var array<int, string> $pct */
        $pct = ServiceAcceptance::query()
            ->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->select('id'))
            ->groupBy('purchase_order_line_id')
            ->selectRaw('purchase_order_line_id, max(cumulative_pct) as pct')
            ->pluck('pct', 'purchase_order_line_id')
            ->map(fn (mixed $value): string => (string) BigDecimal::of((string) $value)->toScale(4, RoundingMode::HalfUp))
            ->all();

        return $pct;
    }

    /**
     * Lines of the given types with qty still open (ordered − received > 0).
     *
     * @param  list<LineType>  $types
     * @return list<PurchaseOrderLine>
     */
    private function openLines(PurchaseOrder $order, array $types): array
    {
        return array_values(PurchaseOrderLine::query()
            ->with('uom:id,symbol')
            ->where('purchase_order_id', $order->id)
            ->whereIn('line_type', $types)
            ->whereColumn('qty_received', '<', 'qty_ordered')
            ->orderBy('line_no')
            ->get()
            ->all());
    }

    /** @return list<array<string, mixed>> */
    private function receipts(PurchaseOrder $order): array
    {
        /** @var array<int, string> $overReceipts latest over-receipt approval status per receipt draft */
        $overReceipts = [];

        foreach (ReceiptApproval::query()->where('purchase_order_id', $order->id)->orderBy('id')->get() as $approval) {
            $overReceipts[$approval->stock_document_id] = $approval->status->value;
        }

        $canRequest = Gate::allows('inventory.documents.create');

        return array_values(StockDocument::query()
            ->withCount('lines')
            ->where('source_type', $order->getMorphClass())
            ->where('source_id', $order->id)
            ->where('doc_type', DocumentType::Receipt)
            ->where('status', '!=', DocumentStatus::Cancelled)
            ->orderBy('id')
            ->get()
            ->map(fn (StockDocument $document): array => [
                'id' => $document->id,
                'number' => $document->number,
                'over_receipt' => $overReceipts[$document->id] ?? null,
                // A draft that went over the tolerance after it was created and has no live request yet.
                'can_request_approval' => $canRequest && $this->receiptApprovals->canRequest($document, $order),
                'status' => $document->status->value,
                'status_label' => $document->status->label(),
                'posting_date' => $document->posting_date->toDateString(),
                'line_count' => (int) $document->getAttribute('lines_count'),
                'is_reversal' => $document->isReversal(),
                'reversed' => $document->reversed_by_id !== null,
            ])->all());
    }

    /** @return list<array<string, mixed>> */
    private function deliveries(PurchaseOrder $order): array
    {
        return array_values(PurchaseReceipt::query()
            ->with(['line', 'receiver:id,name'])
            ->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->select('id'))
            ->orderBy('id')
            ->get()
            ->map(fn (PurchaseReceipt $receipt): array => [
                'id' => $receipt->id,
                'line' => $receipt->line?->description,
                'qty' => $this->qty($receipt->qty).' '.($receipt->line?->unitLabel() ?? ''),
                'date' => $receipt->received_at->toDateString(),
                'by' => $receipt->receiver?->name,
                'note' => $receipt->note,
            ])->all());
    }

    /** @return list<array<string, mixed>> */
    private function acceptances(PurchaseOrder $order): array
    {
        return array_values(ServiceAcceptance::query()
            ->with(['line', 'acceptor:id,name'])
            ->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->select('id'))
            ->orderBy('id')
            ->get()
            ->map(fn (ServiceAcceptance $acceptance): array => [
                'id' => $acceptance->id,
                'line' => $acceptance->line?->description,
                'pct' => Format::raw($acceptance->pct_accepted),
                'cumulative_pct' => Format::raw($acceptance->cumulative_pct),
                'date' => $acceptance->accepted_at->toDateString(),
                'by' => $acceptance->acceptor?->name,
                'note' => $acceptance->note,
            ])->all());
    }

    private function qty(string $value): string
    {
        $scale = BigDecimal::of($value)->strippedOfTrailingZeros()->getScale();

        return Format::number($value, max(0, min(4, $scale)));
    }
}
