<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\InventoryException;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\LandedCost;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\StockDocumentLine;
use App\Models\Supplier;
use App\Models\User;
use App\Purchasing\Enums\ChargeType;
use App\Purchasing\Enums\LandedCostStatus;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\SplitMethod;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Props for the import shipment / landed cost screens. Charge, basis and total money is null without
 * purchasing.prices.view; the cost preview and the stored allocation need inventory.costs.view.
 */
class LandedCostPresenter
{
    public function __construct(private readonly LandedCostService $landedCosts) {}

    public function enabled(): bool
    {
        return $this->landedCosts->enabled();
    }

    public function showPrices(): bool
    {
        return Gate::allows('purchasing.prices.view');
    }

    public function showCosts(): bool
    {
        return Gate::allows('inventory.costs.view');
    }

    /**
     * Linked landed costs on the purchase order page.
     *
     * @return array{enabled: bool, items: list<array<string, mixed>>}
     */
    public function forOrder(PurchaseOrder $order): array
    {
        if (! $this->enabled()) {
            return ['enabled' => false, 'items' => []];
        }

        $items = LandedCost::query()
            ->where('company_id', $order->company_id)
            ->whereIn('id', DB::table('landed_cost_lines as l')
                ->join('stock_document_lines as s', 's.id', '=', 'l.stock_document_line_id')
                ->join('purchase_order_lines as p', 'p.id', '=', 's.purchase_order_line_id')
                ->where('p.purchase_order_id', $order->id)
                ->select('l.landed_cost_id'))
            ->orderByDesc('id')
            ->get();

        return [
            'enabled' => true,
            'items' => array_values($items->map(fn (LandedCost $landedCost): array => [
                'id' => $landedCost->id,
                'number' => $landedCost->number,
                'kind_label' => $landedCost->kind->label(),
                'status' => $landedCost->status->value,
                'status_label' => $landedCost->status->label(),
            ])->all()),
        ];
    }

    /** @return array<string, mixed> */
    public function row(LandedCost $landedCost, bool $prices): array
    {
        return [
            'id' => $landedCost->id,
            'number' => $landedCost->number,
            'kind' => $landedCost->kind->value,
            'reference' => $landedCost->reference,
            'split_label' => $landedCost->split_method->label(),
            'status' => $landedCost->status->value,
            'status_label' => $landedCost->status->label(),
            'posting_date' => $landedCost->posting_date->toDateString(),
            'total_cost' => $prices ? Format::money($landedCost->total_cost) : null,
            'total_input_vat' => $prices ? Format::money($landedCost->total_input_vat) : null,
        ];
    }

    /** @return array<string, mixed> */
    public function form(?LandedCost $landedCost, string $kind, ?int $orderId): array
    {
        $prices = $this->showPrices();
        $selected = [];

        if ($landedCost !== null) {
            $landedCost->load(['lines', 'charges']);
            $selected = $landedCost->lines->pluck('stock_document_line_id')->all();
        }

        $lines = $this->landedCosts->candidates($orderId);
        $have = array_map(fn (StockDocumentLine $line): int => $line->id, $lines);
        $missing = array_values(array_diff($selected, $have));

        if ($missing !== []) {
            $extra = StockDocumentLine::query()->whereIn('id', $missing)->with(['document', 'item', 'uom'])->get();
            $lines = [...$lines, ...$extra->all()];
        }

        $orders = $this->orderMap($lines);
        $multi = PurchasingSetting::current()->enabled(PurchasingFeature::MultiCurrency);

        return [
            'landedCost' => $landedCost === null ? null : [
                'id' => $landedCost->id,
                'number' => $landedCost->number,
                'kind' => $landedCost->kind->value,
                'split_method' => $landedCost->split_method->value,
                'posting_date' => $landedCost->posting_date->toDateString(),
                'reference' => $landedCost->reference,
                'notes' => $landedCost->notes,
                'lines' => array_values($landedCost->lines->map(fn ($line): array => [
                    'stock_document_line_id' => $line->stock_document_line_id,
                    'basis_weight' => Decimal::trim($line->basis_weight),
                    'basis_volume' => Decimal::trim($line->basis_volume),
                ])->all()),
                'charges' => array_values($landedCost->charges->map(fn ($charge): array => [
                    'charge_type' => $charge->charge_type->value,
                    'supplier_id' => $charge->supplier_id,
                    'description' => $charge->description,
                    'currency' => $charge->currency,
                    'fx_rate' => Decimal::trim($charge->fx_rate),
                    'amount' => Decimal::trim($charge->amount),
                    'treatment' => $charge->treatment->value,
                ])->all()),
            ],
            'kind' => $landedCost === null ? $kind : $landedCost->kind->value,
            'orderId' => $orderId,
            'today' => now()->toDateString(),
            'candidates' => array_map(fn (StockDocumentLine $line): array => [
                'id' => $line->id,
                'receipt' => $line->document->number ?? '—',
                'received_on' => $line->document?->posting_date->toDateString(),
                'order' => $orders[(int) $line->getAttribute('purchase_order_line_id')] ?? null,
                'item' => $line->item === null ? '—' : $line->item->sku.' · '.$line->item->name,
                'unit' => $line->uom->symbol ?? '',
                'qty' => Format::raw($line->qty),
                'value' => $prices ? Format::money(BigDecimal::of($line->qty)->multipliedBy($line->unit_cost ?? '0')) : null,
            ], $lines),
            'suppliers' => Supplier::query()
                ->where('company_id', Company::current()->id)
                ->where('status', 'active')
                ->orderBy('name')
                ->get(['id', 'name', 'currency'])
                ->map(fn (Supplier $supplier): array => ['id' => $supplier->id, 'name' => $supplier->name, 'currency' => $supplier->currency])
                ->all(),
            'chargeTypes' => array_map(fn (ChargeType $type): array => ['value' => $type->value, 'label' => $type->label()], ChargeType::cases()),
            'splitMethods' => array_map(fn (SplitMethod $method): array => ['value' => $method->value, 'label' => $method->label()], SplitMethod::cases()),
            'multiCurrency' => $multi,
        ];
    }

    /** @return array<string, mixed> */
    public function show(LandedCost $landedCost, ?User $user): array
    {
        $landedCost->load(['lines.receiptLine.document', 'lines.receiptLine.item', 'lines.receiptLine.uom', 'charges.supplier:id,name', 'allocations']);
        $prices = $this->showPrices();
        $costs = $this->showCosts();
        $draft = $landedCost->status === LandedCostStatus::Draft;
        $shares = $this->landedCosts->allocate($landedCost);
        $warnings = $draft ? $this->landedCosts->reversedLines($landedCost) : [];
        $preview = collect();

        if ($draft && $costs && $warnings === [] && BigDecimal::of($landedCost->total_cost)->isPositive()) {
            try {
                $preview = collect($this->landedCosts->preview($landedCost))->keyBy('line_id');
            } catch (InventoryException $exception) {
                $warnings[] = 'The cost preview is not available: '.$exception->getMessage();
            }
        }

        $stored = $landedCost->allocations->keyBy('stock_document_line_id');
        $totalBasis = BigDecimal::zero();
        $column = $landedCost->split_method->column();

        foreach ($landedCost->lines as $line) {
            $totalBasis = $totalBasis->plus((string) ($line->getAttribute($column) ?? '0'));
        }

        $orders = $this->orderMap(array_values($landedCost->lines->map(fn ($line) => $line->receiptLine)->filter()->all()));
        $goods = BigDecimal::zero();
        $rows = [];

        foreach ($landedCost->lines as $line) {
            $receipt = $line->receiptLine;
            $goods = $goods->plus($line->basis_value);
            $basis = BigDecimal::of((string) ($line->getAttribute($column) ?? '0'));
            $amount = $shares[$line->stock_document_line_id] ?? '0';
            $where = $preview->get($line->stock_document_line_id);
            $done = $stored[$line->stock_document_line_id] ?? null;

            $rows[] = [
                'id' => $line->stock_document_line_id,
                'receipt' => $receipt?->document->number ?? '—',
                'order' => $orders[(int) $receipt?->getAttribute('purchase_order_line_id')] ?? null,
                'item' => $receipt?->item === null ? '—' : $receipt->item->sku.' · '.$receipt->item->name,
                'unit' => $receipt?->uom->symbol ?? '',
                'qty' => Format::raw($line->basis_qty),
                'basis_value' => $prices ? Format::money($line->basis_value) : null,
                'basis_weight' => Format::raw($line->basis_weight),
                'basis_volume' => Format::raw($line->basis_volume),
                'share_pct' => $totalBasis->isPositive() ? (string) $basis->multipliedBy(100)->dividedBy($totalBasis, 1, RoundingMode::HalfUp) : '0',
                'allocated' => $costs ? Format::money($done === null ? $amount : $done->amount) : null,
                'where' => $costs ? $this->where($where, $done) : null,
            ];
        }

        return [
            'landedCost' => [
                'id' => $landedCost->id,
                'number' => $landedCost->number,
                'kind' => $landedCost->kind->value,
                'kind_label' => $landedCost->kind->label(),
                'status' => $landedCost->status->value,
                'status_label' => $landedCost->status->label(),
                'split_method' => $landedCost->split_method->value,
                'split_label' => $landedCost->split_method->label(),
                'posting_date' => $landedCost->posting_date->toDateString(),
                'reference' => $landedCost->reference,
                'notes' => $landedCost->notes,
                'posted_at' => $landedCost->posted_at?->toIso8601String(),
                'cancelled_at' => $landedCost->cancelled_at?->toIso8601String(),
                'cancel_reason' => $landedCost->cancel_reason,
            ],
            'lines' => $rows,
            'charges' => array_values($landedCost->charges->map(fn ($charge): array => [
                'id' => $charge->id,
                'type_label' => $charge->charge_type->label(),
                'description' => $charge->description,
                'supplier' => $charge->supplier?->name,
                'currency' => $charge->currency,
                'fx_rate' => Decimal::trim($charge->fx_rate),
                'amount' => $prices ? Format::money($charge->amount) : null,
                'amount_php' => $prices ? Format::money($charge->amount_php) : null,
                'treatment' => $charge->treatment->value,
                'treatment_label' => $charge->treatment->label(),
            ])->all()),
            'totals' => [
                'goods' => $prices ? Format::money($goods) : null,
                'cost' => $prices ? Format::money($landedCost->total_cost) : null,
                'input_vat' => $prices ? Format::money($landedCost->total_input_vat) : null,
                'landed' => $prices ? Format::money($goods->plus($landedCost->total_cost)) : null,
            ],
            'warnings' => $warnings,
            'previewVisible' => $costs,
            'can' => [
                'view_prices' => $prices,
                'view_costs' => $costs,
                'edit' => $draft && Gate::allows('purchasing.orders.create'),
                'cancel' => $draft && Gate::allows('purchasing.orders.create'),
                'post' => $draft && $warnings === [] && Gate::allows('accounting.journals.post') && $costs && $landedCost->created_by !== $user?->id,
            ],
            'sod_blocked' => $draft && $landedCost->created_by === $user?->id && Gate::allows('accounting.journals.post'),
            'accounts' => [
                'credit' => PurchasingSetting::current()->account('accrued_import'),
                'input_vat' => PurchasingSetting::current()->account('input_vat'),
            ],
        ];
    }

    /**
     * Where one allocation goes: from the preview (draft) or the stored result (posted).
     *
     * @param  array<string, mixed>|null  $where
     * @return array<string, string|null>|null
     */
    private function where(?array $where, mixed $done): ?array
    {
        if ($done !== null) {
            return [
                'on_hand' => Format::money($done->on_hand_share),
                'wip' => Format::money($done->to_wip),
                'cogs' => Format::money($done->to_cogs),
                'other' => Format::money($done->to_other),
                'old_unit_cost' => Format::cost($done->old_unit_cost),
                'new_unit_cost' => Format::cost($done->new_unit_cost),
                'on_hand_qty' => null,
                'consumed_qty' => null,
            ];
        }

        if ($where === null) {
            return null;
        }

        return [
            'on_hand' => Format::money($where['to_inventory']),
            'wip' => Format::money($where['to_wip']),
            'cogs' => Format::money($where['to_cogs']),
            'other' => Format::money($where['to_other']),
            'old_unit_cost' => Format::cost($where['old_unit_cost']),
            'new_unit_cost' => Format::cost($where['new_unit_cost']),
            'on_hand_qty' => Format::raw($where['on_hand_qty']),
            'consumed_qty' => Format::raw($where['consumed_qty']),
        ];
    }

    /**
     * PO line id => the order it belongs to.
     *
     * @param  list<StockDocumentLine>  $lines
     * @return array<int, array{id: int, number: string, supplier: string|null, currency: string}>
     */
    private function orderMap(array $lines): array
    {
        $ids = array_values(array_unique(array_filter(array_map(fn (StockDocumentLine $line): ?int => $line->getAttribute('purchase_order_line_id') === null ? null : (int) $line->getAttribute('purchase_order_line_id'), $lines))));

        if ($ids === []) {
            return [];
        }

        $map = [];

        foreach (DB::table('purchase_order_lines as l')
            ->join('purchase_orders as o', 'o.id', '=', 'l.purchase_order_id')
            ->leftJoin('suppliers as s', 's.id', '=', 'o.supplier_id')
            ->whereIn('l.id', $ids)
            ->get(['l.id as line_id', 'o.id', 'o.number', 'o.currency', 's.name as supplier']) as $row) {
            $map[(int) $row->line_id] = ['id' => (int) $row->id, 'number' => (string) $row->number, 'supplier' => $row->supplier === null ? null : (string) $row->supplier, 'currency' => (string) $row->currency];
        }

        return $map;
    }
}
