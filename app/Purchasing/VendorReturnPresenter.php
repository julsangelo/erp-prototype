<?php

namespace App\Purchasing;

use App\Approvals\ApprovalService;
use App\Inventory\Enums\LocationType;
use App\Inventory\Format;
use App\Models\ApprovalStep;
use App\Models\DebitMemo;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\ReasonCode;
use App\Models\VendorReturn;
use App\Models\VendorReturnLine;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\ReturnSettlement;
use App\Purchasing\Enums\VendorReturnStatus;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Gate;

/**
 * Props for the returns to vendor screens. Money (unit costs, amounts, debit memo totals) is null without
 * purchasing.prices.view.
 */
class VendorReturnPresenter
{
    public function __construct(
        private readonly VendorReturnService $returns,
        private readonly ApprovalService $approvals,
        private readonly PurchaseOrderProgress $progress,
    ) {}

    public function enabled(): bool
    {
        return PurchasingSetting::current()->enabled(PurchasingFeature::VendorReturns);
    }

    public function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    /**
     * The returns part of the purchase order page.
     *
     * @return array{enabled: bool, can_create: bool, items: list<array<string, mixed>>}
     */
    public function forOrder(PurchaseOrder $order): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false, 'can_create' => false, 'items' => []];
        }

        $manage = Gate::allows('purchasing.returns.manage');

        return [
            'enabled' => true,
            'can_create' => $manage && $this->returns->returnable($order) !== [],
            'items' => array_values(VendorReturn::query()
                ->where('purchase_order_id', $order->id)
                ->orderByDesc('id')
                ->get()
                ->map(fn (VendorReturn $return): array => [
                    'id' => $return->id,
                    'number' => $return->number,
                    'status' => $return->status->value,
                    'status_label' => $return->status->label(),
                    'settlement_label' => $return->settlement->label(),
                ])->all()),
        ];
    }

    /** @return array<string, mixed> */
    public function row(VendorReturn $return, bool $prices): array
    {
        $return->loadMissing(['supplier:id,name', 'order:id,number']);

        return [
            'id' => $return->id,
            'number' => $return->number,
            'supplier' => $return->supplier?->name,
            'order' => $return->order === null ? null : ['id' => $return->order->id, 'number' => $return->order->number],
            'settlement_label' => $return->settlement->label(),
            'status' => $return->status->value,
            'status_label' => $return->status->label(),
            'total' => $prices ? Format::money($this->returns->totals($return)['total']) : null,
            'created_at' => $return->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public function create(PurchaseOrder $order): array
    {
        $order->loadMissing('supplier');
        $prices = $this->showPrices();
        $rows = [];

        foreach ($this->returns->returnable($order) as $row) {
            $line = $row['line'];
            $rows[] = [
                'id' => $line->id,
                'receipt' => $line->document->number ?? '—',
                'received_on' => $line->document?->posting_date->toDateString(),
                'item' => $line->item === null ? '—' : $line->item->sku.' · '.$line->item->name,
                'lot_no' => $line->lot->lot_no ?? $line->lot_no,
                'unit' => $line->uom->symbol ?? '',
                'received' => Format::raw($line->qty),
                'available' => Format::raw($row['available']),
                'unit_cost' => $prices ? Format::cost($line->unit_cost) : null,
                'location_id' => $line->to_location_id,
            ];
        }

        return [
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'supplier' => $order->supplier?->name,
                'status_label' => $order->status->label(),
            ],
            'lines' => $rows,
            // Drop-ship: lines are the customer deliveries and the goods come back from the customer.
            'dropship' => $order->is_dropship,
            'locations' => $order->is_dropship ? [] : Location::query()
                ->where('company_id', $order->company_id)
                ->where('type', LocationType::Internal)
                ->where('status', 'active')
                ->orderBy('code')
                ->get()
                ->map(fn (Location $location): array => ['id' => $location->id, 'label' => $location->code.' · '.$location->name])->values()->all(),
            'reasonCodes' => ReasonCode::query()
                ->where('company_id', $order->company_id)
                ->where('status', 'active')
                ->orderBy('code')
                ->get()
                ->map(fn (ReasonCode $code): array => ['id' => $code->id, 'label' => $code->code.' · '.$code->name])->values()->all(),
            'settlements' => array_map(fn (ReturnSettlement $settlement): array => [
                'value' => $settlement->value,
                'label' => $settlement->label(),
                'help' => $settlement->help(),
                'allowed' => $settlement !== ReturnSettlement::Replacement || $this->progress->isReceivable($order),
            ], ReturnSettlement::cases()),
            'can' => ['view_prices' => $prices],
        ];
    }

    /** @return array<string, mixed> */
    public function show(VendorReturn $return): array
    {
        $return->loadMissing(['supplier', 'order', 'creator:id,name', 'stockDocument:id,number', 'lines.item:id,sku,name', 'lines.uom:id,symbol', 'lines.lot:id,lot_no', 'lines.fromLocation:id,code', 'lines.reasonCode:id,code,name']);
        $prices = $this->showPrices();
        $totals = $this->returns->totals($return);
        $manage = Gate::allows('purchasing.returns.manage');
        $status = $return->status;
        $memos = $return->debitMemos()->get();

        return [
            'return' => [
                ...$this->row($return, $prices),
                'settlement' => $return->settlement->value,
                'settlement_help' => $return->settlement->help(),
                'reason' => $return->reason,
                'created_by' => $return->creator?->name,
                'submitted_at' => $return->submitted_at?->toIso8601String(),
                'approved_at' => $return->approved_at?->toIso8601String(),
                'shipped_at' => $return->shipped_at?->toIso8601String(),
                'settled_at' => $return->settled_at?->toIso8601String(),
                'cancelled_at' => $return->cancelled_at?->toIso8601String(),
                'cancel_reason' => $return->cancel_reason,
                'document' => $return->stockDocument === null ? null : ['id' => $return->stockDocument->id, 'number' => $return->stockDocument->number],
                'lines' => $return->lines->map(fn (VendorReturnLine $line): array => [
                    'id' => $line->id,
                    'item' => $line->item === null ? '—' : $line->item->sku.' '.$line->item->name,
                    'lot_no' => $line->lot->lot_no ?? null,
                    'from' => $line->fromLocation->code ?? '—',
                    'qty' => Format::raw($line->qty),
                    'unit' => $line->uom->symbol ?? '',
                    'unit_cost' => $prices ? Format::cost($line->unit_cost) : null,
                    'amount' => $prices ? Format::money(BigDecimal::of($line->qty)->multipliedBy($line->unit_cost)) : null,
                    'reason' => $line->reasonCode === null ? null : $line->reasonCode->code.' · '.$line->reasonCode->name,
                ])->values()->all(),
            ],
            'totals' => $prices ? ['net' => Format::money($totals['net']), 'vat' => Format::money($totals['vat']), 'total' => Format::money($totals['total'])] : null,
            'debitMemos' => $memos->map(fn (DebitMemo $memo): array => [
                'id' => $memo->id,
                'number' => $memo->number,
                'status_label' => $memo->status->label(),
                'total' => $prices ? Format::money($memo->total) : null,
            ])->values()->all(),
            'stages' => $this->stages($return, $memos->first()),
            'approval' => array_values($this->approvals->steps($return)->map(fn (ApprovalStep $step): array => [
                'step' => $step->step,
                'role_name' => $step->approverRole?->name,
                'approver_name' => $step->approver?->name,
                'status_label' => $step->status->label(),
                'acted_at' => $step->acted_at?->toIso8601String(),
                'comment' => $step->comment,
            ])->all()),
            'can' => [
                'submit' => $manage && $status === VendorReturnStatus::Draft,
                'ship' => $manage && Gate::allows('inventory.documents.post') && $status === VendorReturnStatus::Approved,
                'cancel' => $manage && $status->isCancellable(),
                'mark_refunded' => $manage && $status === VendorReturnStatus::Shipped && $return->settlement === ReturnSettlement::Refund,
            ],
        ];
    }

    /**
     * The progress bar: label and whether it is done / current.
     *
     * @return list<array{label: string, state: string}>
     */
    private function stages(VendorReturn $return, ?DebitMemo $memo): array
    {
        $position = match ($return->status) {
            VendorReturnStatus::Draft, VendorReturnStatus::ForApproval => 0,
            VendorReturnStatus::Approved => 1,
            VendorReturnStatus::Shipped => 3,
            VendorReturnStatus::Settled => 4,
            VendorReturnStatus::Cancelled => -1,
        };
        $settle = match ($return->settlement) {
            ReturnSettlement::DebitMemo => 'Debit memo'.($memo === null ? '' : ' '.$memo->number),
            ReturnSettlement::Replacement => 'Replacement',
            ReturnSettlement::Refund => 'Refund',
        };
        $labels = [$return->status === VendorReturnStatus::ForApproval ? 'For approval' : 'Draft', 'Approved', 'Shipped back', $settle, 'Settled'];

        return array_map(fn (string $label, int $at): array => [
            'label' => $label,
            'state' => $position < 0 ? 'todo' : ($at < $position || ($return->status === VendorReturnStatus::Settled) ? 'done' : ($at === $position ? 'current' : 'todo')),
        ], $labels, array_keys($labels));
    }
}
