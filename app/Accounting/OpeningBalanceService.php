<?php

namespace App\Accounting;

use App\Accounting\Enums\LedgerMode;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\GlJournalLine;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Posts a single, balanced opening journal and makes its lines immutable like every other GL posting. */
class OpeningBalanceService
{
    /** @param  list<array{account_id: int, debit: string, credit: string, memo?: string|null}>  $rows */
    public function post(User $user, string $date, array $rows): GlJournal
    {
        return DB::transaction(function () use ($user, $date, $rows): GlJournal {
            $company = Company::current();
            $settings = AccountingSetting::query()->where('company_id', $company->id)->lockForUpdate()->firstOrFail();

            if ($settings->ledger_mode !== LedgerMode::BuiltIn) {
                throw ValidationException::withMessages(['entries' => 'GL opening balances are available only when the built-in general ledger is enabled.']);
            }

            if ($settings->books_closed_until !== null && $date <= $settings->books_closed_until->toDateString()) {
                throw ValidationException::withMessages(['date' => 'The books are closed through '.$settings->books_closed_until->toDateString().'. Choose a later opening date.']);
            }

            if (GlJournal::query()->where('company_id', $company->id)->where('source_type', 'opening_balance')->exists()) {
                throw ValidationException::withMessages(['entries' => 'Opening balances have already been posted. Use a correcting journal to change them.']);
            }

            $accounts = GlAccount::query()->where('company_id', $company->id)->whereIn('id', array_column($rows, 'account_id'))->get()->keyBy('id');
            $offsetAccount = GlAccount::query()->where('company_id', $company->id)->where('code', '3900')->first();

            if (! $offsetAccount instanceof GlAccount || ! $offsetAccount->isPostable()) {
                throw AccountingException::notReady('3900', 'entries');
            }

            $debits = BigDecimal::zero();
            $credits = BigDecimal::zero();

            foreach ($rows as $row) {
                $account = $accounts->get($row['account_id']);

                if (! $account instanceof GlAccount || ! $account->isPostable() || $account->code === '3900') {
                    throw ValidationException::withMessages(['entries' => 'Choose active, postable accounts from this company. Opening balance equity is calculated automatically.']);
                }

                $debits = $debits->plus($row['debit']);
                $credits = $credits->plus($row['credit']);
            }

            if ($debits->isZero() && $credits->isZero()) {
                throw ValidationException::withMessages(['entries' => 'Enter at least one non-zero opening balance.']);
            }

            $offset = $debits->minus($credits);
            $lines = [];

            foreach ($rows as $row) {
                $lines[] = [
                    'account_id' => $row['account_id'],
                    'debit' => $row['debit'],
                    'credit' => $row['credit'],
                    'memo' => $row['memo'] ?? null,
                ];
            }

            if (! $offset->isZero()) {
                $lines[] = [
                    'account_id' => $offsetAccount->id,
                    'debit' => $offset->isNegative() ? (string) $offset->abs()->toScale(4) : '0.0000',
                    'credit' => $offset->isPositive() ? (string) $offset->toScale(4) : '0.0000',
                    'memo' => 'Opening balance offset',
                ];
            }

            $journal = GlJournal::query()->create([
                'company_id' => $company->id,
                'source_type' => 'opening_balance',
                'source_id' => null,
                'source_label' => 'Opening balances',
                'entry_date' => $date,
                'total' => (string) ($debits->isGreaterThan($credits) ? $debits : $credits)->toScale(4),
                'entry_count' => count($lines),
                'posted_by' => $user->id,
                'posted_at' => now(),
            ]);

            foreach ($lines as $line) {
                GlJournalLine::query()->create([
                    'company_id' => $company->id,
                    'journal_id' => $journal->id,
                    'account_id' => $line['account_id'],
                    'entry_date' => $date,
                    'debit' => $line['debit'],
                    'credit' => $line['credit'],
                    'memo' => $line['memo'],
                    'source_line_type' => 'opening_balance',
                ]);
            }

            ActivityLogger::record('accounting.opening_balances.posted', $journal, "Posted GL opening balances as of {$date}.", ['line_count' => count($lines)]);

            return $journal;
        }, attempts: 3);
    }
}
