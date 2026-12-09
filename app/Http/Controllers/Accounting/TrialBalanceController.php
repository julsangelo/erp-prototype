<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\ChartResolver;
use App\Accounting\LedgerReports;
use App\Http\Controllers\Controller;
use App\Inventory\Format;
use App\Support\XlsxTable;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Accounting › Trial balance (accounting.ledger.view): net debit or credit per account as of a date from posted GL
 * lines, header subtotals, totals and a Difference line that must be zero; a banner counts pending entries.
 */
class TrialBalanceController extends Controller
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly LedgerReports $reports,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('accounting.ledger.view');
        $this->chart->companyId();
        $asOf = $this->asOf($request);
        $trial = $this->reports->trialBalance($asOf);
        $money = fn (BigDecimal $value): string => $value->isZero() ? '' : Format::money($value);

        return Inertia::render('accounting/trial-balance/index', [
            'asOf' => $asOf->toDateString(),
            'monthStart' => $asOf->startOfMonth()->toDateString(),
            'rows' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'code' => $row['code'],
                'name' => $row['name'],
                'depth' => $row['depth'],
                'is_header' => $row['is_header'],
                'debit' => $money($row['debit']),
                'credit' => $money($row['credit']),
            ], $trial['rows']),
            'totals' => [
                'debit' => Format::money($trial['debit']),
                'credit' => Format::money($trial['credit']),
                'difference' => Format::money($trial['difference']),
                'balanced' => $trial['difference']->isZero(),
            ],
            'pending' => $this->reports->pendingCount($asOf),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('accounting.ledger.view');
        $this->chart->companyId();
        $asOf = $this->asOf($request);
        $trial = $this->reports->trialBalance($asOf);
        $amount = fn (BigDecimal $value): ?float => $value->isZero() ? null : $value->toFloat();
        $rows = [['Code', 'Account', 'Header', 'Debit', 'Credit']];

        foreach ($trial['rows'] as $row) {
            $rows[] = [$row['code'], str_repeat('  ', $row['depth']).$row['name'], $row['is_header'] ? 'Subtotal' : '', $amount($row['debit']), $amount($row['credit'])];
        }

        $rows[] = ['', 'Total', '', $trial['debit']->toFloat(), $trial['credit']->toFloat()];
        $rows[] = ['', 'Difference', '', $trial['difference']->toFloat(), null];
        $path = tempnam(sys_get_temp_dir(), 'tb');
        abort_if($path === false, 500);
        (new XlsxTable)->addSheet('Trial balance '.$asOf->toDateString(), $rows)->save($path);

        return response()->download($path, "trial-balance-{$asOf->toDateString()}.xlsx")->deleteFileAfterSend();
    }

    private function asOf(Request $request): CarbonImmutable
    {
        $value = $request->input('as_of');

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false
            ? CarbonImmutable::parse($value)->startOfDay()
            : CarbonImmutable::today();
    }
}
