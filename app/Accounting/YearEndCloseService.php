<?php

namespace App\Accounting;

use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\LedgerMode;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\GlJournalLine;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Closes a completed fiscal year into retained earnings and advances the books-closed date atomically. */
class YearEndCloseService
{
    public function close(User $user, string $date): GlJournal
    {
        return DB::transaction(function () use ($user, $date): GlJournal {
            $company = Company::current();
            $settings = AccountingSetting::query()->where('company_id', $company->id)->lockForUpdate()->firstOrFail();
            if ($settings->ledger_mode !== LedgerMode::BuiltIn) {
                throw ValidationException::withMessages(['date' => 'Year-end close is available only with the built-in general ledger.']);
            }
            $end = CarbonImmutable::parse($date);
            if ($end->isAfter(CarbonImmutable::today())) {
                throw ValidationException::withMessages(['date' => 'A future fiscal year cannot be closed.']);
            }
            $month = $settings->fiscal_year_start_month;
            $startYear = (int) $end->format('Y') - ((int) $end->format('n') < $month ? 1 : 0);
            $start = CarbonImmutable::create($startYear, $month, 1);
            $fiscalEnd = $start->addYear()->subDay();
            if (! $end->isSameDay($fiscalEnd)) {
                throw ValidationException::withMessages(['date' => 'Choose the fiscal year end: '.$fiscalEnd->toDateString().'.']);
            }
            if ($settings->books_closed_until !== null && $date <= $settings->books_closed_until->toDateString()) {
                throw ValidationException::withMessages(['date' => 'The books are already closed through '.$settings->books_closed_until->toDateString().'. Choose the next fiscal year end.']);
            }
            if (GlJournal::query()->where('company_id', $company->id)->where('source_type', 'year_end_close')->where('source_id', $startYear)->exists()) {
                throw ValidationException::withMessages(['date' => 'This fiscal year has already been closed.']);
            }
            foreach (['inventory_journal_entries', 'purchase_journal_entries'] as $table) {
                if (DB::table($table)->where('company_id', $company->id)->where('status', 'pending')->whereDate('entry_date', '<=', $date)->exists()) {
                    throw ValidationException::withMessages(['date' => 'Post or export all pending inventory and purchasing journals dated through the close date first.']);
                }
            }

            $retained = GlAccount::query()->where('company_id', $company->id)->where('code', '3100')->where('is_header', false)->where('status', 'active')->first();
            if (! $retained instanceof GlAccount) {
                throw AccountingException::notReady('3100', 'date');
            }
            $profitTypes = [AccountType::Income->value, AccountType::CostOfSales->value, AccountType::Expense->value];
            $balances = GlJournalLine::query()->join('gl_accounts', 'gl_accounts.id', '=', 'gl_journal_lines.account_id')
                ->join('gl_journals', 'gl_journals.id', '=', 'gl_journal_lines.journal_id')
                ->where('gl_journal_lines.company_id', $company->id)->whereIn('gl_accounts.type', $profitTypes)
                ->whereDate('gl_journal_lines.entry_date', '>=', $start->toDateString())->whereDate('gl_journal_lines.entry_date', '<=', $date)
                ->where('gl_journals.source_type', '!=', 'year_end_close')
                ->groupBy('gl_accounts.id')->selectRaw('gl_accounts.id, coalesce(sum(gl_journal_lines.debit),0) debit, coalesce(sum(gl_journal_lines.credit),0) credit')
                ->get();
            $debits = BigDecimal::zero();
            $credits = BigDecimal::zero();
            $lines = [];
            foreach ($balances as $balance) {
                $net = BigDecimal::of((string) $balance->debit)->minus((string) $balance->credit);
                if ($net->isZero()) {
                    continue;
                }
                $amount = (string) $net->abs()->toScale(4);
                $line = ['account_id' => (int) $balance->id, 'debit' => $net->isNegative() ? $amount : '0.0000', 'credit' => $net->isPositive() ? $amount : '0.0000', 'memo' => 'Close fiscal year'];
                $lines[] = $line;
                $debits = $debits->plus($line['debit']);
                $credits = $credits->plus($line['credit']);
            }
            $offset = $credits->minus($debits);
            if (! $offset->isZero()) {
                $line = ['account_id' => $retained->id, 'debit' => $offset->isPositive() ? (string) $offset->toScale(4) : '0.0000', 'credit' => $offset->isNegative() ? (string) $offset->abs()->toScale(4) : '0.0000', 'memo' => 'Transfer fiscal year result to retained earnings'];
                $lines[] = $line;
                $debits = $debits->plus($line['debit']);
                $credits = $credits->plus($line['credit']);
            }
            if (! $debits->isEqualTo($credits)) {
                throw ValidationException::withMessages(['date' => 'The close entries do not balance. Review posted GL lines before closing.']);
            }

            $prefix = 'YE-'.$end->format('Y').'-';
            $last = GlJournal::query()->where('company_id', $company->id)->where('number', 'like', $prefix.'%')->orderByDesc('number')->value('number');
            $sequence = is_string($last) ? ((int) substr($last, -5)) + 1 : 1;
            $journal = GlJournal::query()->create([
                'company_id' => $company->id, 'source_type' => 'year_end_close', 'source_id' => $startYear,
                'number' => $prefix.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
                'source_label' => 'Year-end close FY '.$start->format('Y').'–'.$end->format('Y'), 'entry_date' => $date,
                'total' => (string) $debits->toScale(4), 'entry_count' => count($lines), 'posted_by' => $user->id, 'posted_at' => now(),
            ]);
            foreach ($lines as $line) {
                GlJournalLine::query()->create([
                    'company_id' => $company->id, 'journal_id' => $journal->id, 'account_id' => $line['account_id'],
                    'entry_date' => $date, 'debit' => $line['debit'], 'credit' => $line['credit'], 'memo' => $line['memo'], 'source_line_type' => 'year_end_close',
                ]);
            }
            $settings->forceFill(['books_closed_until' => $date])->save();
            ActivityLogger::record('accounting.year_end_closed', $journal, "Closed fiscal year through {$date}.", ['line_count' => count($lines), 'fiscal_year_start' => $start->toDateString()]);

            return $journal;
        }, attempts: 3);
    }
}
