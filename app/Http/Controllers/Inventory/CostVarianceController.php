<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\CostVarianceReport;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderVariance;
use App\Models\WorkCenter;
use App\Support\SimpleXlsxWriter;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Standard cost variance report (inventory.reports.view; amounts need inventory.costs.view).
 * Displayed variances follow the mockup: standard − actual, so a negative number is unfavourable.
 */
class CostVarianceController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly CostVarianceReport $report) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.reports.view');

        $filters = $this->filters($request);
        $costs = $this->canSeeCosts();
        $orders = $this->report->orders($filters['period'], $filters['item'], $filters['work_center']);
        $totals = $this->report->totals($orders);
        $selected = $orders->firstWhere('id', $filters['order']) ?? $orders->first();
        $money = fn (BigDecimal $value): ?string => $costs ? Format::money($value) : null;
        $ppv = $this->report->purchasePriceVariance($filters['period'], $filters['item']);

        return Inertia::render('inventory/reports/cost-variance', [
            'filters' => $filters,
            'periods' => $this->periods(),
            'products' => $this->products(),
            'workCenters' => WorkCenter::query()->where('company_id', Company::current()->id)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (WorkCenter $center): array => ['value' => (string) $center->id, 'label' => "{$center->code} · {$center->name}"])->values()->all(),
            'kpis' => [
                'standard' => $money($totals['standard']),
                'actual' => $money($totals['actual']),
                'variance' => $money($totals['variance']->negated()),
                'variance_percent' => $costs && $totals['percent'] !== null ? Format::number($totals['percent']->abs(), 2) : null,
                'variance_tone' => $this->tone($totals['variance']),
                'order_count' => $totals['count'],
                'ppv' => $money($ppv->negated()),
                'ppv_account' => VarianceAccounts::code(VarianceAccounts::PPV),
            ],
            'orders' => $orders->map(function (ProductionOrder $order) use ($money): array {
                $row = $this->report->row($order);
                $precision = $order->item->baseUom->rounding_precision ?? 4;

                return [
                    'id' => $order->id,
                    'number' => $order->number,
                    'product' => $order->item->name ?? '',
                    'good_qty' => Format::qty($order->produced_qty, $precision).' '.($order->item->baseUom->symbol ?? ''),
                    'standard' => $money($row['standard']),
                    'actual' => $money($row['actual']),
                    'variance' => $money($row['variance']->negated()),
                    'tone' => $this->tone($row['variance']),
                ];
            })->values()->all(),
            'breakdown' => $selected === null ? null : $this->breakdown($selected, $money),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('inventory.reports.view');

        $filters = $this->filters($request);
        $costs = $this->canSeeCosts();
        $orders = $this->report->orders($filters['period'], $filters['item'], $filters['work_center']);
        $amount = fn (BigDecimal $value): ?float => $costs ? $value->toFloat() : null;
        $byOrder = [['Order', 'Product', 'Good qty', 'Standard', 'Actual', 'Variance (standard − actual)', 'Result']];
        $causes = [['Order', 'Cause', 'Detail', 'Account', 'Amount (standard − actual)']];

        foreach ($orders as $order) {
            $row = $this->report->row($order);
            $byOrder[] = [
                $order->number, $order->item->name ?? '', BigDecimal::of($order->produced_qty)->toFloat(),
                $amount($row['standard']), $amount($row['actual']), $amount($row['variance']->negated()), $this->toneLabel($row['variance']),
            ];

            foreach ($order->variances as $variance) {
                $causes[] = [$order->number, $variance->cause->label(), $variance->detail, $variance->account, $amount(BigDecimal::of($variance->amount)->negated())];
            }
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'cv');
        (new SimpleXlsxWriter)->addSheet('By order', $byOrder)->addSheet('By cause', $causes)->save($path);

        return response()->download($path, "cost-variance-{$filters['period']}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /**
     * @param  \Closure(BigDecimal): (string|null)  $money
     * @return array<string, mixed>
     */
    private function breakdown(ProductionOrder $order, \Closure $money): array
    {
        $item = $order->item;
        $snapshot = $order->bom_snapshot ?? [];
        $total = BigDecimal::zero();
        $rows = [];

        foreach ($this->report->breakdown($order) as $variance) {
            /** @var ProductionOrderVariance $variance */
            $total = $total->plus($variance->amount);
            $rows[] = [
                'cause' => $variance->cause->label(),
                'detail' => $variance->detail,
                'account' => $variance->account,
                'amount' => $money(BigDecimal::of($variance->amount)->negated()),
                'tone' => $this->tone(BigDecimal::of($variance->amount)),
            ];
        }

        return [
            'order' => ['id' => $order->id, 'number' => $order->number],
            'standard_unit_cost' => $money($this->report->standardUnitCost($order, $item)),
            'uom' => $item->baseUom->symbol ?? '',
            'bom_version' => isset($snapshot['version']) && is_scalar($snapshot['version']) ? (string) $snapshot['version'] : null,
            'is_standard' => $item !== null && $item->costing_method->value === 'standard',
            'rows' => $rows,
            'total' => $money($total->negated()),
            'total_tone' => $this->tone($total),
        ];
    }

    /** @return array{period: string, item: int|null, work_center: int|null, order: int|null} */
    private function filters(Request $request): array
    {
        $period = $this->queryString($request, 'period');

        return [
            'period' => preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $period) === 1 ? $period : CarbonImmutable::today()->format('Y-m'),
            'item' => $this->queryInt($request, 'item'),
            'work_center' => $this->queryInt($request, 'work_center'),
            'order' => $this->queryInt($request, 'order'),
        ];
    }

    /** @return list<array{value: string, label: string}> the last 12 months */
    private function periods(): array
    {
        $month = CarbonImmutable::today()->startOfMonth();
        $periods = [];

        for ($i = 0; $i < 12; $i++) {
            $periods[] = ['value' => $month->format('Y-m'), 'label' => $month->format('F Y')];
            $month = $month->subMonth();
        }

        return $periods;
    }

    /** @return list<array{value: string, label: string}> items made by production orders */
    private function products(): array
    {
        $ids = ProductionOrder::query()->where('company_id', Company::current()->id)->where('status', ProductionOrderStatus::Closed)->distinct()->pluck('item_id');

        $products = [];

        foreach (Item::query()->whereIn('id', $ids)->where('status', RecordStatus::Active)->orderBy('sku')->get(['id', 'sku', 'name']) as $item) {
            $products[] = ['value' => (string) $item->id, 'label' => "{$item->sku} · {$item->name}"];
        }

        return $products;
    }

    /** Badge tone: unfavourable (actual above standard) → danger, favourable → success. */
    private function tone(BigDecimal $variance): string
    {
        return $variance->isPositive() ? 'danger' : ($variance->isNegative() ? 'success' : 'muted');
    }

    private function toneLabel(BigDecimal $variance): string
    {
        return $variance->isPositive() ? 'Unfavourable' : ($variance->isNegative() ? 'Favourable' : 'On standard');
    }
}
