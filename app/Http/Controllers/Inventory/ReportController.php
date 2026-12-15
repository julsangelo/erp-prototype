<?php

namespace App\Http\Controllers\Inventory;

use App\Accounting\ChartResolver;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Exports\BirInventoryWorkbook;
use App\Inventory\Exports\BirSwornDeclaration;
use App\Inventory\Format;
use App\Inventory\InventoryReportService;
use App\Models\Company;
use App\Models\Item;
use App\Models\StockMove;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\CsvCell;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Inventory reports: stock valuation (with GL reconciliation and NRV write-down), BIR inventory list, inventory book.
 */
class ReportController extends Controller
{
    use InventoryPages;

    /** @var array<string, string> BIR tab key => label */
    public const array BIR_TABS = ['rm' => 'Raw materials', 'wip' => 'WIP', 'fg' => 'Finished goods', 'supplies' => 'Supplies'];

    public function __construct(private readonly InventoryReportService $reports) {}

    public function valuation(Request $request): Response
    {
        Gate::authorize('inventory.reports.view');

        $asOf = $this->queryDate($request, 'as_of') ?: CarbonImmutable::today()->toDateString();
        $warehouse = $this->queryInt($request, 'warehouse');
        $groupBy = $request->query('group') === 'class' ? 'class' : 'category';
        $costs = $this->canSeeCosts();
        $data = $this->reports->valuation($asOf, $warehouse, $groupBy);
        $total = $data['total'];
        $money = fn (BigDecimal $value): ?string => $costs ? Format::money($value) : null;

        return Inertia::render('inventory/reports/valuation', [
            'filters' => ['as_of' => $asOf, 'warehouse' => $warehouse, 'group' => $groupBy],
            'warehouses' => $this->warehouses(),
            'kpis' => [
                'inventory_value' => $money($total),
                'item_count' => $data['item_count'],
                'gl_balance' => $warehouse === null ? $money($data['gl_balance']) : null,
                // Accounts mapped to the inventory and wip roles (chart of accounts), summed by the GL KPI.
                'gl_accounts' => implode(', ', app(ChartResolver::class)->mappedCodes(['inventory', 'wip'])),
                'gl_matches' => $warehouse === null ? $data['gl_balance']->isEqualTo($total) : null,
                'pending_entries' => $data['pending_entries'],
                'write_down_needed' => $money($data['write_down_needed']),
                'allowance' => $money($data['allowance']),
                'slow_value' => $money($data['slow_value']),
                'slow_count' => $data['slow_count'],
                'wip_value' => $money($data['wip']),
                'wip_orders' => $data['wip_orders'],
            ],
            'groups' => array_map(fn (array $group): array => [
                'label' => $group['label'],
                'costing' => $group['costing'],
                'items' => $group['items'],
                'value' => $money($group['value']),
                'share' => $total->isPositive() ? (string) $group['value']->multipliedBy(100)->dividedBy($total, 0, RoundingMode::HalfUp).'%' : '—',
            ], $data['groups']),
            'nrvRows' => $costs ? array_map(fn (array $row): array => [
                'item_id' => $row['item']->id,
                'sku' => $row['item']->sku,
                'item' => $row['item']->name,
                'qty' => Format::qty($row['qty'], $row['item']->baseUom->rounding_precision ?? 4).' '.($row['item']->baseUom->symbol ?? ''),
                'qty_raw' => Format::raw($row['qty']),
                'unit_cost' => Format::cost($row['unit_cost']),
                'unit_cost_raw' => Format::raw($row['unit_cost']),
                'nrv' => $row['nrv'] === null ? null : Format::raw($row['nrv']),
                'write_down' => Format::money($row['write_down']),
            ], array_slice($data['nrv_rows'], 0, 200)) : [],
            'canPostWriteDown' => $costs && Gate::allows('accounting.journals.post'),
        ]);
    }

    public function writeDown(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');

        $data = $request->validate([
            'nrv' => ['present', 'array'],
            'nrv.*.item_id' => ['required', 'integer'],
            'nrv.*.nrv' => ['nullable', 'numeric', 'min:0'],
        ]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $companyItems = Item::query()->where('company_id', Company::current()->id)->whereIn('id', array_column($data['nrv'], 'item_id'))->pluck('id')->all();
        $values = [];

        foreach ($data['nrv'] as $row) {
            if (in_array((int) $row['item_id'], $companyItems, true)) {
                $values[(int) $row['item_id']] = isset($row['nrv']) ? (string) $row['nrv'] : null;
            }
        }

        $entry = $this->reports->postWriteDown($user, $values);
        Inertia::flash('message', 'Write-down of '.Format::money($entry->amount).' posted (Dr '.$entry->debit_account.' / Cr '.$entry->credit_account.').');

        return to_route('inventory.reports.valuation');
    }

    public function bir(Request $request): Response
    {
        Gate::authorize('inventory.reports.view');

        $year = $this->year($request);
        $tab = array_key_exists((string) $request->query('tab'), self::BIR_TABS) ? (string) $request->query('tab') : 'rm';
        $tabs = $this->reports->birList($year);
        $costs = $this->canSeeCosts();

        return Inertia::render('inventory/reports/bir', [
            'filters' => ['year' => $year, 'tab' => $tab],
            'years' => range((int) now()->year, (int) now()->year - 4),
            'header' => $this->reports->taxpayerHeader($request->user() instanceof User ? $request->user() : null),
            'tabs' => array_map(fn (string $key, string $label): array => ['key' => $key, 'label' => $label, 'count' => count($tabs[$key])], array_keys(self::BIR_TABS), self::BIR_TABS),
            'rows' => array_map(fn (array $row): array => $this->birRow($row, $costs), $tabs[$tab]),
            'total' => $costs ? Format::money(array_reduce($tabs[$tab], fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row['total']), BigDecimal::zero())) : null,
            'dueDate' => sprintf('30 Jan %d', $year + 1),
        ]);
    }

    public function birExport(Request $request, BirInventoryWorkbook $workbook): BinaryFileResponse
    {
        Gate::authorize('inventory.reports.view');

        $year = $this->year($request);
        $header = $this->reports->taxpayerHeader($request->user() instanceof User ? $request->user() : null);
        $path = $this->temporaryFile('bir');
        $workbook->save($workbook->build(self::BIR_TABS, $this->reports->birList($year), $header, $year, $this->canSeeCosts()), $path);

        return response()->download($path, "bir-inventory-list-{$year}.xlsx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend();
    }

    /** The sworn declaration that goes with the annual inventory list (.docx), with the same per-class totals. */
    public function birDeclaration(Request $request, BirSwornDeclaration $declaration): BinaryFileResponse
    {
        Gate::authorize('inventory.reports.view');

        $year = $this->year($request);
        $totals = array_map(fn (array $rows): array => [
            'count' => count($rows),
            'total' => array_reduce($rows, fn (BigDecimal $sum, array $row): BigDecimal => $sum->plus($row['total']), BigDecimal::zero()),
        ], $this->reports->birList($year));
        $path = $this->temporaryFile('bird');
        $declaration->save($declaration->build(Company::current(), $year, self::BIR_TABS, $totals, $this->canSeeCosts()), $path);

        return response()->download($path, "bir-sworn-declaration-{$year}.docx", [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ])->deleteFileAfterSend();
    }

    public function book(Request $request): Response|RedirectResponse
    {
        Gate::authorize('inventory.reports.view');

        $filters = $this->bookFilters($request);
        $costs = $this->canSeeCosts();
        $moves = $this->reports->bookQuery($filters['from'], $filters['to'], $filters['item'], $filters['warehouse'])
            ->paginate(50, ['*'], 'page', $filters['page']);

        if ($moves->currentPage() > $moves->lastPage()) {
            return to_route('inventory.reports.book', [...$filters, 'page' => $moves->lastPage()]);
        }

        return Inertia::render('inventory/reports/book', [
            'filters' => $filters,
            'warehouses' => $this->warehouses(),
            'items' => Item::query()->where('company_id', Company::current()->id)->orderBy('sku')->limit(500)->get(['id', 'sku', 'name'])
                ->map(fn (Item $item): array => ['value' => (string) $item->id, 'label' => "{$item->sku} · {$item->name}"])->values()->all(),
            'header' => $this->reports->taxpayerHeader($request->user() instanceof User ? $request->user() : null),
            'lines' => $moves->through(function (StockMove $move) use ($costs): array {
                $line = $this->reports->bookLine($move);

                return $costs ? $line : [...$line, 'unit_price' => null, 'amount' => null];
            }),
        ]);
    }

    public function bookExport(Request $request): StreamedResponse
    {
        Gate::authorize('inventory.reports.view');

        $filters = $this->bookFilters($request);
        $costs = $this->canSeeCosts();
        $query = $this->reports->bookQuery($filters['from'], $filters['to'], $filters['item'], $filters['warehouse']);
        $header = $this->reports->taxpayerHeader($request->user() instanceof User ? $request->user() : null);

        return response()->streamDownload(function () use ($query, $costs, $header): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['Taxpayer', CsvCell::safe($header['taxpayer']), 'TIN', CsvCell::safe($header['tin']), 'Software', $header['software']], escape: '');
            fputcsv($out, ['Date', 'Reference', 'Item code', 'Item name', 'Description', 'Unit', 'Qty in', 'Qty out', 'Unit price', 'Amount'], escape: '');

            $query->chunk(500, function ($moves) use ($out, $costs): void {
                foreach ($moves as $move) {
                    $line = $this->reports->bookLine($move);
                    fputcsv($out, [
                        $line['date'], CsvCell::safe($line['reference']), CsvCell::safe($line['item_code']), CsvCell::safe($line['item_name']), CsvCell::safe($line['description']), CsvCell::safe($line['unit']),
                        $line['qty_in'] ?? '', $line['qty_out'] ?? '', $costs ? $line['unit_price'] : '', $costs ? $line['amount'] : '',
                    ], escape: '');
                }
            });

            fclose($out);
        }, "inventory-book-{$filters['from']}-{$filters['to']}.csv", ['Content-Type' => 'text/csv']);
    }

    /** @return array{from: string, to: string, item: int|null, warehouse: int|null, page: int} */
    private function bookFilters(Request $request): array
    {
        $today = CarbonImmutable::today();

        return [
            'from' => $this->queryDate($request, 'from') ?: $today->startOfMonth()->toDateString(),
            'to' => $this->queryDate($request, 'to') ?: $today->toDateString(),
            'item' => $this->queryInt($request, 'item'),
            'warehouse' => $this->queryInt($request, 'warehouse'),
            'page' => $this->pageFilters($request)['page'],
        ];
    }

    /**
     * @param  array{item: Item, reference?: string, note?: string, opening: BigDecimal, in: BigDecimal, out: BigDecimal, closing: BigDecimal, unit_cost: BigDecimal, total: BigDecimal}  $row
     * @return array<string, string|null>
     */
    private function birRow(array $row, bool $costs): array
    {
        $precision = $row['item']->baseUom->rounding_precision ?? 4;

        return [
            'code' => $row['reference'] ?? $row['item']->sku,
            'description' => (isset($row['reference']) ? "{$row['item']->sku} · {$row['item']->name}" : $row['item']->name).(isset($row['note']) ? " ({$row['note']})" : ''),
            'uom' => $row['item']->baseUom->symbol ?? '',
            'opening' => Format::qty($row['opening'], $precision),
            'in' => Format::qty($row['in'], $precision),
            'out' => Format::qty($row['out'], $precision),
            'closing' => Format::qty($row['closing'], $precision),
            'unit_cost' => $costs ? Format::cost($row['unit_cost']) : null,
            'total' => $costs ? Format::money($row['total']) : null,
        ];
    }

    private function temporaryFile(string $prefix): string
    {
        $path = tempnam(sys_get_temp_dir(), $prefix);

        if ($path === false) {
            abort(500);
        }

        return $path;
    }

    private function year(Request $request): int
    {
        $year = filter_var($request->query('year'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => 2100]]);

        return $year === false ? (int) now()->year : $year;
    }

    /** @return list<array{id: int, code: string, name: string}> */
    private function warehouses(): array
    {
        return array_values(Warehouse::query()->where('company_id', Company::current()->id)->where('status', RecordStatus::Active)->orderBy('code')->get(['id', 'code', 'name'])
            ->map(fn (Warehouse $warehouse): array => ['id' => $warehouse->id, 'code' => $warehouse->code, 'name' => $warehouse->name])->all());
    }
}
