<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\LedgerReports;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournalLine;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class GeneralLedgerController extends Controller
{
    public function index(Request $request, LedgerReports $reports): Response
    {
        Gate::authorize('accounting.ledger.view');
        $companyId = Company::current()->id;
        $from = $this->date($request, 'from', CarbonImmutable::today()->startOfMonth()->toDateString());
        $to = $this->date($request, 'to', CarbonImmutable::today()->toDateString());
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $accountId = filter_var($request->input('account_id'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: 0;
        $account = GlAccount::query()->where('company_id', $companyId)->where('is_header', false)->find($accountId);
        $rows = $account instanceof GlAccount ? $reports->linesFor($account->id, $from, $to)->paginate(50)->withQueryString() : null;
        $opening = $account instanceof GlAccount ? $reports->balanceBefore($account->id, $from) : ['debit' => null, 'credit' => null];

        return Inertia::render('accounting/general-ledger/index', [
            'filters' => ['account_id' => $account instanceof GlAccount ? $account->id : 0, 'from' => $from, 'to' => $to],
            'accounts' => GlAccount::query()->where('company_id', $companyId)->where('is_header', false)->orderBy('code')->get(['id', 'code', 'name'])->map(fn (GlAccount $row): array => ['value' => (string) $row->id, 'label' => $row->code.' '.$row->name])->all(),
            'account' => $account instanceof GlAccount ? ['id' => $account->id, 'code' => $account->code, 'name' => $account->name] : null,
            'opening' => ['debit' => $opening['debit'] === null ? null : (string) $opening['debit'], 'credit' => $opening['credit'] === null ? null : (string) $opening['credit']],
            'period' => $account instanceof GlAccount ? $this->periodTotals($account->id, $from, $to) : null,
            'lines' => $rows?->through(function (GlJournalLine $line): array {
                $journal = $line->journal;

                return [
                    'id' => $line->id,
                    'date' => $line->entry_date->toDateString(),
                    'journal_id' => $line->journal_id,
                    'source' => ($journal->number === null ? '' : $journal->number.' · ').($journal->source_label ?? ucfirst(str_replace('_', ' ', $journal->source_type))),
                    'memo' => $line->memo,
                    'debit' => $line->debit,
                    'credit' => $line->credit,
                ];
            }),
        ]);
    }

    /** @return array{debit: string, credit: string} */
    private function periodTotals(int $accountId, string $from, string $to): array
    {
        $row = GlJournalLine::query()->where('company_id', Company::current()->id)->where('account_id', $accountId)
            ->whereDate('entry_date', '>=', $from)->whereDate('entry_date', '<=', $to)
            ->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')->first();

        return ['debit' => (string) ($row->debit ?? '0'), 'credit' => (string) ($row->credit ?? '0')];
    }

    private function date(Request $request, string $key, string $default): string
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && CarbonImmutable::hasFormat($value, 'Y-m-d')
            ? CarbonImmutable::parse($value)->toDateString()
            : $default;
    }
}
