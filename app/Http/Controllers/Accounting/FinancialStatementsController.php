<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\YearEndCloseService;
use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\GlJournalLine;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class FinancialStatementsController extends Controller
{
    public function index(Request $request): Response
    {
        Gate::authorize('accounting.ledger.view');
        $companyId = Company::current()->id;
        $settings = AccountingSetting::current();
        $today = CarbonImmutable::today();
        $fiscalStart = $this->fiscalStart($today, $settings->fiscal_year_start_month);
        $defaultClose = $fiscalStart->subDay()->toDateString();
        $from = $this->queryDate($request, 'from', $today->startOfMonth()->toDateString());
        $to = $this->queryDate($request, 'to', $today->toDateString());
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        $asOf = $this->queryDate($request, 'as_of', $today->toDateString());

        $accounts = GlAccount::query()->where('company_id', $companyId)->where('is_header', false)->orderBy('code')->get();
        $periodTotals = $this->totals($companyId, $from, $to, excludeClose: true);
        $incomeRows = [];
        $income = BigDecimal::zero();
        $costs = BigDecimal::zero();
        $expenses = BigDecimal::zero();
        foreach ($accounts as $account) {
            if (! in_array($account->type, [AccountType::Income, AccountType::CostOfSales, AccountType::Expense], true)) {
                continue;
            }
            [$debit, $credit] = $periodTotals[$account->id] ?? [BigDecimal::zero(), BigDecimal::zero()];
            $amount = $account->normal_balance->value === 'credit' ? $credit->minus($debit) : $debit->minus($credit);
            if ($amount->isZero()) {
                continue;
            }
            $incomeRows[] = ['code' => $account->code, 'name' => $account->name, 'type' => $account->type->label(), 'amount' => (string) $amount->toScale(4)];
            match ($account->type) {
                AccountType::Income => $income = $income->plus($amount),
                AccountType::CostOfSales => $costs = $costs->plus($amount),
                AccountType::Expense => $expenses = $expenses->plus($amount),
            };
        }
        $netIncome = $income->minus($costs)->minus($expenses);

        $allTotals = $this->totals($companyId, null, $asOf);
        $balanceGroups = ['assets' => [], 'liabilities' => [], 'equity' => []];
        $balanceTotals = ['assets' => BigDecimal::zero(), 'liabilities' => BigDecimal::zero(), 'equity' => BigDecimal::zero()];
        foreach ($accounts as $account) {
            if (! in_array($account->type, [AccountType::Asset, AccountType::Liability, AccountType::Equity], true)) {
                continue;
            }
            [$debit, $credit] = $allTotals[$account->id] ?? [BigDecimal::zero(), BigDecimal::zero()];
            $amount = $account->normal_balance->value === 'credit' ? $credit->minus($debit) : $debit->minus($credit);
            if ($amount->isZero()) {
                continue;
            }
            $group = match ($account->type) {
                AccountType::Asset => 'assets', AccountType::Liability => 'liabilities', default => 'equity'
            };
            $balanceGroups[$group][] = ['code' => $account->code, 'name' => $account->name, 'amount' => (string) $amount->toScale(4)];
            $balanceTotals[$group] = $balanceTotals[$group]->plus($amount);
        }
        $asOfStart = $this->fiscalStart(CarbonImmutable::parse($asOf), $settings->fiscal_year_start_month);
        $closedThisYear = GlJournal::query()->where('company_id', $companyId)->where('source_type', 'year_end_close')
            ->where('source_id', (int) $asOfStart->format('Y'))->whereDate('entry_date', '<=', $asOf)->exists();
        $currentEarnings = BigDecimal::zero();
        if (! $closedThisYear) {
            $ytd = $this->totals($companyId, $asOfStart->toDateString(), $asOf, excludeClose: true);
            foreach ($accounts as $account) {
                if (! in_array($account->type, [AccountType::Income, AccountType::CostOfSales, AccountType::Expense], true)) {
                    continue;
                }
                [$debit, $credit] = $ytd[$account->id] ?? [BigDecimal::zero(), BigDecimal::zero()];
                $amount = $account->normal_balance->value === 'credit' ? $credit->minus($debit) : $debit->minus($credit);
                $currentEarnings = $currentEarnings->plus(match ($account->type) {
                    AccountType::Income => $amount, default => $amount->negated()
                });
            }
        }
        if (! $currentEarnings->isZero()) {
            $balanceGroups['equity'][] = ['code' => '', 'name' => 'Current fiscal year earnings', 'amount' => (string) $currentEarnings->toScale(4)];
            $balanceTotals['equity'] = $balanceTotals['equity']->plus($currentEarnings);
        }

        return Inertia::render('accounting/financial-statements/index', [
            'from' => $from, 'to' => $to, 'asOf' => $asOf, 'closeDate' => $defaultClose,
            'incomeStatement' => ['rows' => $incomeRows, 'income' => (string) $income->toScale(4), 'costs' => (string) $costs->toScale(4), 'expenses' => (string) $expenses->toScale(4), 'net' => (string) $netIncome->toScale(4)],
            'balanceSheet' => ['groups' => $balanceGroups, 'totals' => array_map(fn (BigDecimal $v): string => (string) $v->toScale(4), $balanceTotals), 'currentEarnings' => (string) $currentEarnings->toScale(4)],
            'closedUntil' => $settings->books_closed_until?->toDateString(), 'enabled' => $settings->ledger_mode === LedgerMode::BuiltIn,
        ]);
    }

    public function close(Request $request, YearEndCloseService $service): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today']]);
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $journal = $service->close($user, (string) $data['date']);
        Inertia::flash('message', "Fiscal year closed with journal {$journal->number}.");

        return to_route('accounting.financial-statements.index', ['as_of' => $data['date']]);
    }

    /** @return array<int, array{BigDecimal,BigDecimal}> */
    private function totals(int $companyId, ?string $from, string $to, bool $excludeClose = false): array
    {
        $query = GlJournalLine::query()->where('gl_journal_lines.company_id', $companyId)->whereDate('gl_journal_lines.entry_date', '<=', $to);
        if ($from !== null) {
            $query->whereDate('gl_journal_lines.entry_date', '>=', $from);
        }
        if ($excludeClose) {
            $query->join('gl_journals', 'gl_journals.id', '=', 'gl_journal_lines.journal_id')->where('gl_journals.source_type', '!=', 'year_end_close');
        }

        $result = [];
        foreach ($query->selectRaw('gl_journal_lines.account_id, coalesce(sum(gl_journal_lines.debit),0) debit, coalesce(sum(gl_journal_lines.credit),0) credit')
            ->groupBy('gl_journal_lines.account_id')->get() as $row) {
            $result[(int) $row->account_id] = [BigDecimal::of((string) $row->debit), BigDecimal::of((string) $row->credit)];
        }

        return $result;
    }

    private function fiscalStart(CarbonImmutable $date, int $month): CarbonImmutable
    {
        $year = (int) $date->format('n') < $month ? (int) $date->format('Y') - 1 : (int) $date->format('Y');

        return CarbonImmutable::create($year, $month, 1);
    }

    private function queryDate(Request $request, string $key, string $default): string
    {
        $value = $request->query($key);

        return is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 && CarbonImmutable::hasFormat($value, 'Y-m-d')
            ? CarbonImmutable::parse($value)->toDateString() : $default;
    }
}
