<?php

namespace App\Purchasing;

use App\Accounting\Enums\AccountType;
use App\Approvals\ApprovalService;
use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Format;
use App\Manufacturing\Enums\BomStatus;
use App\Models\ActivityLog;
use App\Models\ApprovalStep;
use App\Models\BlanketAgreement;
use App\Models\BlanketAgreementLine;
use App\Models\Bom;
use App\Models\Company;
use App\Models\DebitMemo;
use App\Models\Department;
use App\Models\GlAccount;
use App\Models\Item;
use App\Models\Location;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderRevision;
use App\Models\PurchaseRequest;
use App\Models\PurchaseRequestLine;
use App\Models\PurchasingSetting;
use App\Models\Rfq;
use App\Models\RfqQuote;
use App\Models\Supplier;
use App\Models\SupplierInvoice;
use App\Models\Uom;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\Purchasing\Enums\ApprovalStepStatus;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RevisionStatus;
use App\Purchasing\Enums\VatType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Page props of the purchase order screens (show and form). Display strings are pre-formatted
 * without a currency symbol; form values are raw decimals without trailing zeros.
 */
class PurchaseOrderPresenter
{
    /** Status steps of the step bar, in order. */
    private const array STEPS = [
        PurchaseOrderStatus::Draft,
        PurchaseOrderStatus::ForApproval,
        PurchaseOrderStatus::Approved,
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
        PurchaseOrderStatus::Billed,
        PurchaseOrderStatus::Closed,
    ];

    public function __construct(
        private readonly ApprovalService $approvals,
        private readonly ReceivingPresenter $receiving,
        private readonly VendorReturnPresenter $vendorReturns,
    ) {}

    /** @return array<string, mixed> */
    public function show(PurchaseOrder $order): array
    {
        $order->loadMissing(['supplier', 'department', 'shipTo', 'buyer:id,name', 'creator:id,name', 'canceller:id,name', 'closer:id,name', 'lines.item:id,sku,name', 'lines.uom:id,symbol', 'lines.deliverTo', 'lines.bom:id,code,version']);
        $settings = PurchasingSetting::current();
        $supplier = $order->supplier;
        $tolerance = $supplier?->effectiveTolerance($settings);
        $steps = $this->timeline($order);
        $received = $order->lines->contains(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isPositive());
        $prices = $this->showPrices();

        return [
            'order' => [
                'id' => $order->id,
                'number' => $order->number,
                'revision' => $order->revision,
                'status' => $order->status->value,
                'status_label' => $order->status->labelFor($order->is_dropship),
                'order_date' => $order->order_date->toDateString(),
                'expected_date' => $order->expected_date?->toDateString(),
                'department' => $order->department?->name,
                'ship_to' => $order->shipTo === null ? null : $this->locationLabel($order->shipTo),
                'buyer_name' => $order->buyer?->name,
                'created_by' => $order->creator?->name,
                'currency' => $order->currency,
                'fx_rate' => Format::raw($order->fx_rate),
                'payment_terms_days' => $order->payment_terms_days,
                'match_mode_label' => $order->match_mode->shortLabel(),
                'notes' => $order->notes,
                'dropship' => $this->dropship($order, $settings),
                'void_reason' => $order->void_reason,
                'cancelled_by' => $order->canceller?->name,
                'submitted_at' => $order->submitted_at?->toIso8601String(),
                'approved_at' => $order->approved_at?->toIso8601String(),
                'sent_at' => $order->sent_at?->toIso8601String(),
                'cancelled_at' => $order->cancelled_at?->toIso8601String(),
                'supplier' => $supplier === null ? null : [
                    'id' => $supplier->id,
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'tin' => $supplier->tin,
                    'vat_status_label' => $supplier->vat_status->label(),
                    'matching' => $tolerance === null ? $order->match_mode->shortLabel() : sprintf(
                        '%s, qty ±%s%%, price ±%s%%',
                        $order->match_mode->shortLabel(),
                        Format::raw($tolerance['qty_pct']),
                        Format::raw($tolerance['price_pct']),
                    ),
                ],
                'lines' => $order->lines->map(fn (PurchaseOrderLine $line): array => $this->showLine($order, $line, $prices))->values()->all(),
                'totals' => [
                    'vatable' => $this->money($order->vatable_amount, $prices),
                    'zero_rated_exempt' => $this->money(BigDecimal::of($order->zero_rated_amount)->plus($order->exempt_amount), $prices),
                    'vat' => $this->money($order->vat_amount, $prices),
                    'total' => $this->money($order->total, $prices),
                    'total_php' => $order->currency === 'PHP' ? null : $this->money(BigDecimal::of($order->total)->multipliedBy($order->fx_rate)->toScale(4, RoundingMode::HalfUp), $prices),
                    'ewt' => $this->money($order->ewt_amount, $prices),
                    'net_payable' => $this->money($order->net_payable, $prices),
                    'ewt_note' => $this->ewtNote($order),
                    'prices_include_vat' => $order->prices_include_vat,
                    'ewt_enabled' => $settings->ewt_enabled,
                ],
                'has_receipts' => $received,
                'requests' => $this->requests($order),
                'rfq' => $this->rfq($order),
                'agreements' => $this->agreements($order),
            ],
            'steps' => $this->stepBar($order),
            'nextStep' => $this->nextStep($order, $steps),
            'approval' => $steps,
            'rejection' => $this->rejection($order),
            'pendingAmendment' => $this->pendingAmendment($order, $prices),
            'revisions' => $this->revisions($order, $prices),
            'activity' => $this->activity($order),
            'receiving' => $this->receiving->forOrder($order),
            'billing' => $this->billing($order, $prices),
            'returns' => $this->vendorReturns->forOrder($order),
            'landedCosts' => app(LandedCostPresenter::class)->forOrder($order),
            'subcontracting' => app(SubcontractPresenter::class)->forOrder($order),
            'can' => [...$this->abilities($order, $received), 'view_prices' => $prices],
        ];
    }

    /**
     * Props of the form page: create (order null), edit draft or amend (sent order).
     *
     * @return array<string, mixed>
     */
    public function form(?PurchaseOrder $order, string $mode): array
    {
        $settings = PurchasingSetting::current();

        return [
            'mode' => $mode,
            'order' => $order === null ? null : $this->formValues($order),
            'defaults' => ['order_date' => now()->toDateString()],
            'options' => $this->options($settings, $order),
            'settings' => [
                'prices_include_vat' => $settings->prices_include_vat,
                'ewt_enabled' => $settings->ewt_enabled,
            ],
        ];
    }

    /**
     * Purchase requests behind the order's lines, for the document chain.
     *
     * @return list<array{id: int, number: string}>
     */
    private function requests(PurchaseOrder $order): array
    {
        return array_values(PurchaseRequest::query()
            ->where('company_id', $order->company_id)
            ->whereIn('id', PurchaseRequestLine::query()
                ->whereIn('id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->whereNotNull('request_line_id')->select('request_line_id'))
                ->select('request_id'))
            ->orderBy('number')
            ->get(['id', 'number'])
            ->map(fn (PurchaseRequest $request): array => ['id' => $request->id, 'number' => $request->number])
            ->all());
    }

    /**
     * The quotation request this order was awarded from, for the document chain.
     *
     * @return array{id: int, number: string}|null
     */
    private function rfq(PurchaseOrder $order): ?array
    {
        $rfq = $order->rfq_quote_id === null ? null : Rfq::query()->whereKey(RfqQuote::query()->whereKey($order->rfq_quote_id)->value('rfq_id'))->first(['id', 'number']);

        return $rfq === null ? null : ['id' => $rfq->id, 'number' => $rfq->number];
    }

    /**
     * Blanket agreements the order's lines are called off from.
     *
     * @return list<array{id: int, number: string}>
     */
    private function agreements(PurchaseOrder $order): array
    {
        return array_values(BlanketAgreement::query()
            ->whereIn('id', BlanketAgreementLine::query()
                ->whereIn('id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->whereNotNull('agreement_line_id')->select('agreement_line_id'))
                ->select('agreement_id'))
            ->orderBy('number')
            ->get(['id', 'number'])
            ->map(fn (BlanketAgreement $agreement): array => ['id' => $agreement->id, 'number' => $agreement->number])
            ->all());
    }

    /**
     * The "Deliver to customer" block of a drop-ship order; null for other orders and everywhere
     * while the drop-ship feature is switched off.
     *
     * @return array{customer_name: string|null, contact: string|null, phone: string|null, address: string|null, customer_ref: string|null}|null
     */
    private function dropship(PurchaseOrder $order, PurchasingSetting $settings): ?array
    {
        if (! $order->is_dropship || ! $settings->enabled(PurchasingFeature::Dropship)) {
            return null;
        }

        return [
            'customer_name' => $order->dropship_customer_name,
            'contact' => $order->dropship_contact,
            'phone' => $order->dropship_phone,
            'address' => $order->dropship_address,
            'customer_ref' => $order->dropship_customer_ref,
        ];
    }

    /**
     * Form values for the drop-ship fields; absent while the feature is switched off, so the form
     * neither shows nor sends them.
     *
     * @return array<string, mixed>
     */
    private function dropshipFormValues(PurchaseOrder $order): array
    {
        if (! PurchasingSetting::current()->enabled(PurchasingFeature::Dropship)) {
            return [];
        }

        return [
            'is_dropship' => $order->is_dropship,
            'dropship_customer_name' => $order->dropship_customer_name,
            'dropship_contact' => $order->dropship_contact,
            'dropship_phone' => $order->dropship_phone,
            'dropship_address' => $order->dropship_address,
            'dropship_customer_ref' => $order->dropship_customer_ref,
        ];
    }

    /** @return array<string, mixed> */
    private function formValues(PurchaseOrder $order): array
    {
        $order->loadMissing(['supplier', 'lines']);
        $nextRevision = (int) max($order->revision, (int) PurchaseOrderRevision::query()->where('purchase_order_id', $order->id)->max('revision')) + 1;

        return [
            'id' => $order->id,
            'number' => $order->number,
            'revision' => $order->revision,
            'next_revision' => $nextRevision,
            'status' => $order->status->value,
            'supplier_id' => $order->supplier_id,
            'supplier_name' => $order->supplier?->name,
            'order_date' => $order->order_date->toDateString(),
            'expected_date' => $order->expected_date?->toDateString(),
            'department_id' => $order->department_id,
            'ship_to_location_id' => $order->ship_to_location_id,
            'currency' => $order->currency,
            'fx_rate' => Format::raw($order->fx_rate),
            'payment_terms_days' => $order->payment_terms_days,
            'notes' => $order->notes,
            ...$this->dropshipFormValues($order),
            'lines' => $order->lines->map(fn (PurchaseOrderLine $line): array => [
                'id' => $line->id,
                'request_line_id' => $line->request_line_id,
                'agreement_line_id' => $line->agreement_line_id,
                'line_type' => $line->line_type->value,
                'item_id' => $line->item_id,
                'description' => $line->description,
                'expense_account' => $line->expense_account,
                'asset_class' => $line->asset_class,
                'bom_id' => $line->bom_id,
                'deliver_to_location_id' => $line->deliver_to_location_id,
                'qty' => Format::raw($line->qty_ordered),
                'uom_id' => $line->uom_id,
                'uom_label' => $line->uom_label,
                'unit_price' => Format::raw($line->unit_price),
                'vat_type' => $line->vat_type->value,
                'ewt_atc' => $line->ewt_atc,
                'expected_date' => $line->expected_date?->toDateString(),
                'qty_received' => Format::raw($line->qty_received),
            ])->values()->all(),
        ];
    }

    /**
     * Active BOMs (plus any version a line of this order already uses) for the subcontract line's BOM select.
     *
     * @return list<array{id: int, item_id: int, label: string, active: bool}>
     */
    private function bomOptions(?PurchaseOrder $order): array
    {
        $used = $order === null ? [] : PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->whereNotNull('bom_id')->pluck('bom_id')->all();

        return array_values(Bom::query()
            ->where('company_id', Company::current()->id)
            ->where(fn ($query) => $query->where('status', BomStatus::Active)->orWhereIn('id', $used))
            ->orderBy('code')
            ->orderBy('version')
            ->get()
            ->map(fn (Bom $bom): array => [
                'id' => $bom->id,
                'item_id' => $bom->item_id,
                'label' => $bom->code.' v'.$bom->version,
                'active' => $bom->status === BomStatus::Active,
            ])
            ->all());
    }

    /** @return array<string, mixed> */
    private function options(PurchasingSetting $settings, ?PurchaseOrder $order): array
    {
        $companyId = Company::current()->id;
        $stockLines = $settings->enabled(PurchasingFeature::StockLines);
        $subcontracting = $settings->enabled(PurchasingFeature::Subcontracting);
        $uoms = Uom::query()->where('company_id', $companyId)->where('status', 'active')->orderBy('symbol')->get();
        $items = Item::query()
            ->with(['baseUom', 'conversions'])
            ->where('company_id', $companyId)
            ->where('status', 'active')
            ->where('is_purchasable', true)
            ->orderBy('sku')
            ->get();

        return [
            'expenseAccounts' => GlAccount::query()
                ->where('company_id', $companyId)
                ->where('status', 'active')
                ->where('is_header', false)
                ->whereIn('type', [AccountType::Expense, AccountType::CostOfSales])
                ->orderBy('code')
                ->get(['code', 'name', 'status'])
                ->map(fn (GlAccount $account): array => [
                    'code' => $account->code,
                    'name' => $account->name,
                    'status' => $account->status->value,
                ])
                ->all(),
            'suppliers' => Supplier::query()
                ->where('company_id', $companyId)
                ->where(fn ($query) => $query->where('status', 'active')->when($order !== null, fn ($query) => $query->orWhere('id', $order?->supplier_id)))
                ->orderBy('name')
                ->get()
                ->map(fn (Supplier $supplier): array => [
                    'id' => $supplier->id,
                    'code' => $supplier->code,
                    'name' => $supplier->name,
                    'payment_terms_days' => $supplier->payment_terms_days,
                    'currency' => $supplier->currency,
                    'vat_status' => $supplier->vat_status->value,
                    'default_ewt_atc' => $supplier->default_ewt_atc,
                    'service_ewt_atc' => $supplier->service_ewt_atc,
                    'default_line_type' => $supplier->default_line_type === LineType::Stock && ! $stockLines ? LineType::NonStock->value : $supplier->default_line_type->value,
                    'is_subcontractor' => $subcontracting && $supplier->is_subcontractor,
                ])->values()->all(),
            'items' => $items->map(fn (Item $item): array => [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'stockable' => $item->type === ItemType::Stockable,
                'default_uom_id' => $item->purchase_uom_id ?? $item->base_uom_id,
                'uoms' => $uoms
                    ->filter(fn (Uom $uom): bool => $uom->category_id === $item->baseUom?->category_id || $item->conversions->contains('uom_id', $uom->id))
                    ->map(fn (Uom $uom): array => ['id' => $uom->id, 'symbol' => $uom->symbol])
                    ->values()->all(),
            ])->values()->all(),
            'boms' => $subcontracting ? $this->bomOptions($order) : [],
            'locations' => Location::query()
                ->where('company_id', $companyId)
                ->where('type', LocationType::Internal)
                ->where('status', 'active')
                ->orderBy('code')
                ->get()
                ->map(fn (Location $location): array => ['id' => $location->id, 'label' => $this->locationLabel($location)])
                ->values()->all(),
            'departments' => Department::query()
                ->where('company_id', $companyId)
                ->where('status', 'active')
                ->orderBy('name')
                ->get()
                ->map(fn (Department $department): array => ['id' => $department->id, 'code' => $department->code, 'name' => $department->name])
                ->values()->all(),
            'lineTypes' => array_values(array_map(
                fn (LineType $type): array => ['value' => $type->value, 'label' => $type->label()],
                array_filter(LineType::cases(), fn (LineType $type): bool => in_array($type, LineType::enabledUnder($settings), true)),
            )),
            'vatTypes' => array_map(fn (VatType $type): array => ['value' => $type->value, 'label' => $type->label()], VatType::cases()),
            'ewtCodes' => array_map(fn (array $code): array => [...$code, 'rate' => (string) Format::raw($code['rate'])], EwtCode::all()),
            'currencies' => ['PHP', 'USD', 'EUR', 'JPY', 'CNY', 'SGD', 'AUD'],
            'agreements' => app(BlanketAgreementPresenter::class)->callOffOptions(),
        ];
    }

    /**
     * Supplier invoices that bill this order's lines and the debit memos raised from them, for the document
     * chain next to the receipts. Amounts are null without purchasing.prices.view.
     *
     * @return array{invoices: list<array<string, mixed>>, debit_memos: list<array<string, mixed>>}
     */
    private function billing(PurchaseOrder $order, bool $prices): array
    {
        $invoices = SupplierInvoice::query()
            ->whereHas('lines', fn (Builder $query) => $query->whereIn('purchase_order_line_id', PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->select('id')))
            ->orderBy('id')
            ->get();
        $memos = $invoices->isEmpty() ? collect() : DebitMemo::query()->whereIn('supplier_invoice_id', $invoices->modelKeys())->orderBy('id')->get();

        return [
            'invoices' => array_values($invoices->map(fn (SupplierInvoice $invoice): array => [
                'id' => $invoice->id,
                'number' => $invoice->number,
                'supplier_invoice_no' => $invoice->supplier_invoice_no,
                'invoice_date' => $invoice->invoice_date->toDateString(),
                'status' => $invoice->status->value,
                'status_label' => $invoice->status->label(),
                'total' => $this->money($invoice->total, $prices),
                'currency' => $invoice->currency,
            ])->all()),
            'debit_memos' => array_values($memos->map(fn (DebitMemo $memo): array => [
                'id' => $memo->id,
                'number' => $memo->number,
                'invoice_number' => $invoices->firstWhere('id', $memo->supplier_invoice_id)?->number,
                'status' => $memo->status->value,
                'status_label' => $memo->status->label(),
                'total' => $this->money($memo->total, $prices),
                'currency' => $memo->currency,
            ])->all()),
        ];
    }

    /** Who may see unit prices and amounts; everyone else gets null. */
    private function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    private function money(BigDecimal|string $value, bool $prices): ?string
    {
        return $prices ? Format::money($value) : null;
    }

    /** @return array<string, mixed> */
    private function showLine(PurchaseOrder $order, PurchaseOrderLine $line, bool $prices): array
    {
        return [
            'id' => $line->id,
            'line_no' => $line->line_no,
            'line_type' => $line->line_type->value,
            'line_type_label' => $line->line_type->label(),
            'item' => $line->item === null ? null : $line->item->sku.' '.$line->item->name,
            'description' => $line->description,
            'detail' => match ($line->line_type) {
                LineType::Asset => $line->asset_class === null ? null : 'asset class '.$line->asset_class,
                LineType::Stock => null,
                LineType::Subcontract => $line->bom === null ? null : 'BOM '.$line->bom->code.' v'.$line->bom->version,
                default => $line->expense_account,
            },
            'deliver_to' => $line->deliverTo === null ? null : $this->locationLabel($line->deliverTo),
            'qty' => $this->qty($line->qty_ordered),
            'unit' => $line->unitLabel(),
            'unit_price' => $prices ? Format::number($line->unit_price, $this->priceDecimals($line->unit_price)) : null,
            'amount' => $this->money($line->amount, $prices),
            'vat_type_label' => $line->vat_type->label(),
            'ewt' => $line->ewt_rate === null ? null : Format::raw($line->ewt_rate).'%',
            'qty_received' => $this->qty($line->qty_received),
            'receipt' => $this->receiptLabel($order, $line),
        ];
    }

    private function receiptLabel(PurchaseOrder $order, PurchaseOrderLine $line): string
    {
        if (in_array($order->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::ForApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Cancelled], true)) {
            return '—';
        }

        $received = BigDecimal::of($line->qty_received);

        if ($received->isGreaterThanOrEqualTo($line->qty_ordered)) {
            return match ($line->line_type) {
                LineType::Service => 'Accepted',
                LineType::NonStock => 'Received, no stock move',
                default => 'Received',
            };
        }

        if ($received->isPositive() && $line->line_type === LineType::Service) {
            $pct = $received->multipliedBy(100)->dividedBy($line->qty_ordered, 2, RoundingMode::HalfUp)->strippedOfTrailingZeros();

            return "{$pct}% accepted";
        }

        if ($received->isPositive()) {
            return $this->qty((string) $received).' received';
        }

        return $line->line_type === LineType::Service ? 'Waiting for acceptance' : 'Not received';
    }

    /** Grouped quantity without trailing zeros: "18000.0000" → "18,000", "2.5000" → "2.5". */
    private function qty(string $value): string
    {
        $scale = BigDecimal::of($value)->strippedOfTrailingZeros()->getScale();

        return Format::number($value, max(0, min(4, $scale)));
    }

    /** Two decimals unless the price needs more (up to 6). */
    private function priceDecimals(string $price): int
    {
        $scale = BigDecimal::of($price)->strippedOfTrailingZeros()->getScale();

        return max(2, min(6, $scale));
    }

    /** E.g. "1% goods, 2% service". */
    private function ewtNote(PurchaseOrder $order): ?string
    {
        $parts = [];

        foreach ($order->lines as $line) {
            if ($line->ewt_rate === null) {
                continue;
            }

            $kind = $line->line_type === LineType::Service ? 'service' : 'goods';
            $parts[Format::raw($line->ewt_rate).'% '.$kind] = true;
        }

        return $parts === [] ? null : implode(', ', array_keys($parts));
    }

    private function locationLabel(Location $location): string
    {
        return $location->code.' · '.$location->name;
    }

    /** @return list<array{status: string, label: string, state: string}> */
    private function stepBar(PurchaseOrder $order): array
    {
        $current = array_search($order->status, self::STEPS, true);
        $bar = [];

        foreach (self::STEPS as $position => $status) {
            $bar[] = [
                'status' => $status->value,
                'label' => $status->labelFor($order->is_dropship),
                'state' => $current === false ? 'upcoming' : ($position < $current ? 'done' : ($position === $current ? 'current' : 'upcoming')),
            ];
        }

        return $bar;
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     */
    private function nextStep(PurchaseOrder $order, array $steps): string
    {
        $waiting = null;

        foreach ($steps as $step) {
            if ($step['status'] === ApprovalStepStatus::Waiting->value) {
                $waiting = $step;
            }
        }

        $approver = $waiting === null ? 'an approver' : ($waiting['role_name'] ?? 'an approver');

        return match ($order->status) {
            PurchaseOrderStatus::Draft => 'Next step: check the lines and submit for approval.',
            PurchaseOrderStatus::ForApproval => "Waiting for approval by {$approver}"
                .($waiting === null ? '.' : " (step {$waiting['step']} of ".count($steps).').'),
            PurchaseOrderStatus::Approved => 'Next step: send the purchase order to the supplier.',
            PurchaseOrderStatus::Sent => $order->pending_revision !== null
                ? "Amendment Rev {$order->pending_revision} is waiting for approval by {$approver}. The order stays as sent until it is approved."
                : ($order->is_dropship ? "Next step: confirm delivery once the supplier's DR shows the customer received the goods." : 'Next step: receive the goods or accept the service when they arrive.'),
            PurchaseOrderStatus::PartiallyReceived => $order->is_dropship
                ? 'Next step: confirm the remaining deliveries, or close the order if no more will come.'
                : 'Next step: receive the remaining qty, or close the order if no more will come.',
            PurchaseOrderStatus::Received => 'Next step: match the supplier invoice.',
            PurchaseOrderStatus::Billed => 'Billed. Close the order once payment is settled.',
            PurchaseOrderStatus::Closed => 'Closed'.($order->close_reason === null ? '. No further action.' : ': '.$order->close_reason),
            PurchaseOrderStatus::Cancelled => 'Cancelled'.($order->void_reason === null ? '.' : ': '.$order->void_reason),
        };
    }

    /** @return list<array<string, mixed>> */
    private function timeline(PurchaseOrder $order): array
    {
        return array_values($this->approvals->steps($order)->map(fn (ApprovalStep $step): array => [
            'step' => $step->step,
            'role_name' => $step->targetLabel(),
            'approver_name' => $step->approver?->name,
            'status' => $step->status->value,
            'status_label' => $step->status->label(),
            'acted_at' => $step->acted_at?->toIso8601String(),
            'comment' => $step->comment,
        ])->all());
    }

    /** @return array{by: string|null, comment: string|null, at: string|null}|null */
    private function rejection(PurchaseOrder $order): ?array
    {
        if (! $order->isDraft()) {
            return null;
        }

        // A draft only comes back from approval through a rejection, so the latest rejected step explains it.
        $last = $this->stepsQuery($order)
            ->where('revision', $order->revision)
            ->where('status', ApprovalStepStatus::Rejected)
            ->orderByDesc('id')
            ->with('approver:id,name')
            ->first();

        if ($last === null) {
            return null;
        }

        return ['by' => $last->approver?->name, 'comment' => $last->comment, 'at' => $last->acted_at?->toIso8601String()];
    }

    /** @return array<string, mixed>|null */
    private function pendingAmendment(PurchaseOrder $order, bool $prices): ?array
    {
        if ($order->pending_revision === null) {
            return null;
        }

        $revision = PurchaseOrderRevision::query()
            ->with('creator:id,name')
            ->where('purchase_order_id', $order->id)
            ->where('revision', $order->pending_revision)
            ->first();

        if ($revision === null) {
            return null;
        }

        $current = $this->snapshotOf($order);

        return [
            'revision' => $revision->revision,
            'change_note' => $revision->change_note,
            'created_by' => $revision->creator?->name,
            'created_at' => $revision->created_at?->toIso8601String(),
            'current_total' => $this->money($order->total, $prices),
            'new_total' => $this->money($revision->snapshot['totals']['total'], $prices),
            'changes' => $this->changes($current, $revision->snapshot, $prices),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function revisions(PurchaseOrder $order, bool $prices): array
    {
        $revisions = PurchaseOrderRevision::query()
            ->with(['creator:id,name', 'approver:id,name'])
            ->where('purchase_order_id', $order->id)
            ->orderBy('revision')
            ->get();
        $rejections = $this->stepsQuery($order)
            ->where('status', ApprovalStepStatus::Rejected)
            ->with('approver:id,name')
            ->get()
            ->keyBy('revision');

        $previous = null;
        $rows = [];

        foreach ($revisions as $revision) {
            $rejection = $revision->status === RevisionStatus::Rejected ? $rejections->get($revision->revision) : null;
            $changes = $previous === null ? ['first approval'] : $this->changes($previous, $revision->snapshot, $prices);

            $rows[] = [
                'revision' => $revision->revision,
                'status' => $revision->status->value,
                'status_label' => $revision->status->label(),
                'date' => ($revision->approved_at ?? $revision->created_at)?->toIso8601String(),
                'summary' => implode('; ', $changes === [] ? ['no line changes'] : $changes),
                'change_note' => $revision->change_note,
                'created_by' => $revision->creator?->name,
                'approved_by' => $revision->approver?->name,
                'rejected_by' => $rejection?->approver?->name,
                'rejection_comment' => $rejection?->comment,
                'total' => $this->money($revision->snapshot['totals']['total'], $prices),
            ];

            if ($revision->status === RevisionStatus::Approved) {
                $previous = $revision->snapshot;
            }
        }

        return array_reverse($rows);
    }

    /**
     * Readable differences between two snapshots, e.g. "Glass bottle qty 15,000 → 18,000".
     * Price changes are left out for people who may not see prices.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<string>
     */
    private function changes(array $before, array $after, bool $prices = true): array
    {
        /** @var list<array<string, mixed>> $oldLines */
        $oldLines = is_array($before['lines'] ?? null) ? $before['lines'] : [];
        /** @var list<array<string, mixed>> $newLines */
        $newLines = is_array($after['lines'] ?? null) ? $after['lines'] : [];
        $old = [];

        foreach ($oldLines as $line) {
            $old[(int) ($line['id'] ?? 0)] = $line;
        }

        $changes = [];
        $seen = [];

        foreach ($newLines as $line) {
            $id = (int) ($line['id'] ?? 0);
            $description = (string) ($line['description'] ?? '');
            $previous = $id > 0 ? ($old[$id] ?? null) : null;

            if ($previous === null) {
                $changes[] = "added {$description}";

                continue;
            }

            $seen[$id] = true;

            if (BigDecimal::of((string) $previous['qty_ordered'])->compareTo((string) $line['qty_ordered']) !== 0) {
                $changes[] = sprintf('%s qty %s → %s', $description, $this->qty((string) $previous['qty_ordered']), $this->qty((string) $line['qty_ordered']));
            }

            if ($prices && BigDecimal::of((string) $previous['unit_price'])->compareTo((string) $line['unit_price']) !== 0) {
                $changes[] = sprintf('%s price %s → %s', $description, Format::money((string) $previous['unit_price']), Format::money((string) $line['unit_price']));
            }
        }

        foreach ($old as $id => $line) {
            if (! isset($seen[$id])) {
                $changes[] = 'removed '.($line['description'] ?? 'a line');
            }
        }

        $beforeDate = $before['header']['expected_date'] ?? null;
        $afterDate = $after['header']['expected_date'] ?? null;

        if ($beforeDate !== $afterDate) {
            $changes[] = 'expected date '.($beforeDate ?? '—').' → '.($afterDate ?? '—');
        }

        return $changes;
    }

    /** @return array<string, mixed> */
    private function snapshotOf(PurchaseOrder $order): array
    {
        return app(PurchaseOrderService::class)->snapshot($order);
    }

    /** @return Builder<ApprovalStep> */
    private function stepsQuery(PurchaseOrder $order): Builder
    {
        return ApprovalStep::query()
            ->where('company_id', $order->company_id)
            ->where('document_type', ApprovalDocumentType::PurchaseOrder)
            ->where('document_id', $order->id);
    }

    /** @return list<array{at: string|null, user: string, description: string}> */
    private function activity(PurchaseOrder $order): array
    {
        return array_values(ActivityLog::query()
            ->generalEvents()
            ->with('user:id,name')
            ->where('subject_type', $order->getMorphClass())
            ->where('subject_id', $order->id)
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (ActivityLog $entry): array => [
                'at' => $entry->created_at?->toIso8601String(),
                'user' => $entry->user->name ?? 'System',
                'description' => $entry->description,
            ])->all());
    }

    /** @return array{update: bool, submit: bool, send: bool, cancel: bool, amend: bool} */
    private function abilities(PurchaseOrder $order, bool $received): array
    {
        $create = Gate::allows('purchasing.orders.create');
        $cancellable = in_array($order->status, [PurchaseOrderStatus::Draft, PurchaseOrderStatus::ForApproval, PurchaseOrderStatus::Approved, PurchaseOrderStatus::Sent], true);

        return [
            'update' => $create && $order->isDraft(),
            'submit' => $create && $order->isDraft() && $order->lines->isNotEmpty(),
            'send' => $order->status === PurchaseOrderStatus::Approved && Gate::allows('purchasing.orders.send'),
            'cancel' => $create && $cancellable && ! $received,
            'amend' => $create && $order->isAmendable() && $order->pending_revision === null,
        ];
    }
}
