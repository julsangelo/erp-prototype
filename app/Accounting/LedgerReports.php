<?php

namespace App\Accounting;

use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournalLine;
use Brick\Math\BigDecimal;
use Illuminate\Database\Eloquent\Builder;

/** Read-only queries over the immutable posted general-ledger lines. */
class LedgerReports
{
    /** @return Builder<GlJournalLine> */
    public function linesFor(int $accountId, string $from, string $to): Builder
    {
        return GlJournalLine::query()
            ->with(['account:id,code,name', 'journal:id,source_type,source_label,entry_date,number'])
            ->where('company_id', Company::current()->id)
            ->where('account_id', $accountId)
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->orderBy('entry_date')->orderBy('id');
    }

    /** @return array{debit: BigDecimal, credit: BigDecimal} */
    public function balanceBefore(int $accountId, string $date): array
    {
        $row = GlJournalLine::query()
            ->where('company_id', Company::current()->id)
            ->where('account_id', $accountId)
            ->whereDate('entry_date', '<', $date)
            ->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')
            ->first();

        return [
            'debit' => BigDecimal::of((string) ($row->debit ?? '0')),
            'credit' => BigDecimal::of((string) ($row->credit ?? '0')),
        ];
    }

    /** @return list<array{account: GlAccount, debit: BigDecimal, credit: BigDecimal, debit_balance: BigDecimal, credit_balance: BigDecimal}> */
    public function trialBalance(string $asOf): array
    {
        $totals = GlJournalLine::query()
            ->where('company_id', Company::current()->id)
            ->whereDate('entry_date', '<=', $asOf)
            ->selectRaw('account_id, coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')
            ->groupBy('account_id')
            ->get()->keyBy('account_id');

        $rows = GlAccount::query()->where('company_id', Company::current()->id)
            ->where('is_header', false)->orderBy('code')->get()
            ->map(function (GlAccount $account) use ($totals): array {
                $total = $totals->get($account->id);
                $debit = BigDecimal::of($total === null ? '0' : (string) $total->debit);
                $credit = BigDecimal::of($total === null ? '0' : (string) $total->credit);
                $difference = $debit->minus($credit);

                return [
                    'account' => $account,
                    'debit' => $debit,
                    'credit' => $credit,
                    'debit_balance' => $difference->isPositive() ? $difference : BigDecimal::zero(),
                    'credit_balance' => $difference->isNegative() ? $difference->abs() : BigDecimal::zero(),
                ];
            })->all();

        return array_values($rows);
    }
}
