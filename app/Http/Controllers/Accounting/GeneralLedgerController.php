<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\ChartResolver;
use App\Accounting\LedgerReports;
use App\Http\Controllers\Controller;
use App\Inventory\Format;
use App\Models\GlAccount;
use App\Support\XlsxTable;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Accounting › General ledger (accounting.ledger.view): one account over a period (a month by default): opening
 * balance, posted lines with a running balance and a link to the source document, closing balance; export .xlsx.
 */
class GeneralLedgerController extends Controller
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly LedgerReports $reports,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('accounting.ledger.view');
        [$account, $from, $to] = $this->filters($request);
        $ledger = $account === null ? null : $this->reports->ledger($account, $from, $to);

        return Inertia::render('accounting/ledger/index', [
            'filters' => ['account' => $account?->id, 'from' => $from->toDateString(), 'to' => $to->toDateString()],
            'accounts' => GlAccount::query()->where('company_id', $this->chart->companyId())->where('is_header', false)->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (GlAccount $option): array => ['id' => $option->id, 'code' => $option->code, 'name' => $option->name])->values()->all(),
            'account' => $account === null ? null : [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'type' => $account->type->label(),
                'normal' => $account->normal_balance->value === 'debit' ? 'Dr' : 'Cr',
            ],
            'periods' => $this->periods(),
            'ledger' => $ledger === null ? null : [
                'opening' => self::balance($ledger['opening']),
                'closing' => self::balance($ledger['closing']),
                'debit' => Format::money($ledger['debit']),
                'credit' => Format::money($ledger['credit']),
                'truncated' => $ledger['truncated'],
                'limit' => LedgerReports::LINE_LIMIT,
                'lines' => array_map(fn (array $line): array => [
                    'id' => $line['id'],
                    'date' => $line['date'],
                    'journal' => $line['journal'],
                    'source' => $line['source'],
                    'memo' => $line['memo'],
                    'debit' => $line['debit']->isZero() ? '' : Format::money($line['debit']),
                    'credit' => $line['credit']->isZero() ? '' : Format::money($line['credit']),
                    'balance' => self::balance($line['balance']),
                ], $ledger['lines']),
            ],
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        Gate::authorize('accounting.ledger.view');
        [$account, $from, $to] = $this->filters($request);
        abort_if($account === null, 404);
        $ledger = $this->reports->ledger($account, $from, $to, null);
        $amount = fn (BigDecimal $value): float => $value->toFloat();
        $rows = [
            ['Date', 'Journal', 'Source', 'Memo', 'Debit', 'Credit', 'Balance'],
            [$from->toDateString(), '', '', 'Opening balance', null, null, $amount($ledger['opening'])],
        ];

        foreach ($ledger['lines'] as $line) {
            $rows[] = [$line['date'], $line['journal'], $line['source']['label'], (string) $line['memo'], $line['debit']->isZero() ? null : $amount($line['debit']), $line['credit']->isZero() ? null : $amount($line['credit']), $amount($line['balance'])];
        }

        $rows[] = [$to->toDateString(), '', '', 'Closing balance', $amount($ledger['debit']), $amount($ledger['credit']), $amount($ledger['closing'])];
        $path = tempnam(sys_get_temp_dir(), 'gl');
        abort_if($path === false, 500);
        (new XlsxTable)->addSheet($account->code, $rows)->save($path);

        return response()->download($path, "general-ledger-{$account->code}-{$from->toDateString()}-{$to->toDateString()}.xlsx")->deleteFileAfterSend();
    }

    /** @return array{amount: string, side: 'Dr'|'Cr'|''} */
    public static function balance(BigDecimal $value): array
    {
        return [
            'amount' => Format::money($value->abs()),
            'side' => $value->isPositive() ? 'Dr' : ($value->isNegative() ? 'Cr' : ''),
        ];
    }

    /** @return array{0: GlAccount|null, 1: CarbonImmutable, 2: CarbonImmutable} */
    private function filters(Request $request): array
    {
        $id = filter_var($request->input('account'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $account = $id === false ? null : GlAccount::query()->where('company_id', $this->chart->companyId())->find($id);
        $from = $this->date($request->input('from')) ?? CarbonImmutable::today()->startOfMonth();
        $to = $this->date($request->input('to')) ?? CarbonImmutable::today();

        if ($to->lessThan($from)) {
            [$from, $to] = [$to, $from];
        }

        return [$account, $from, $to];
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && strtotime($value) !== false ? CarbonImmutable::parse($value)->startOfDay() : null;
    }

    /** @return list<array{value: string, label: string, from: string, to: string}> the last 12 months */
    private function periods(): array
    {
        $periods = [];
        $month = CarbonImmutable::today()->startOfMonth();

        for ($i = 0; $i < 12; $i++) {
            $periods[] = [
                'value' => $month->format('Y-m'),
                'label' => $month->format('M Y'),
                'from' => $month->toDateString(),
                'to' => $i === 0 ? CarbonImmutable::today()->toDateString() : $month->endOfMonth()->toDateString(),
            ];
            $month = $month->subMonth();
        }

        return $periods;
    }
}
