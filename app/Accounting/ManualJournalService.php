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

/** Posts a balanced, immutable manual GL journal. */
class ManualJournalService
{
    /** @param list<array{account_id:int,debit:string,credit:string,memo?:string|null}> $rows */
    public function post(User $user, string $date, string $description, array $rows): GlJournal
    {
        return DB::transaction(function () use ($user, $date, $description, $rows): GlJournal {
            $company = Company::current();
            $settings = AccountingSetting::query()->where('company_id', $company->id)->lockForUpdate()->firstOrFail();
            if ($settings->ledger_mode !== LedgerMode::BuiltIn) {
                throw ValidationException::withMessages(['entries' => 'Manual journals are available only with the built-in general ledger.']);
            }
            if ($settings->books_closed_until !== null && $date <= $settings->books_closed_until->toDateString()) {
                throw ValidationException::withMessages(['date' => 'The books are closed through '.$settings->books_closed_until->toDateString().'. Choose a later date.']);
            }

            $accounts = GlAccount::query()->where('company_id', $company->id)->whereIn('id', array_column($rows, 'account_id'))->get()->keyBy('id');
            $debits = BigDecimal::zero();
            $credits = BigDecimal::zero();
            foreach ($rows as $index => $row) {
                $account = $accounts->get($row['account_id']);
                if (! $account instanceof GlAccount || ! $account->isPostable()) {
                    throw ValidationException::withMessages(["entries.{$index}.account_id" => 'Choose an active, postable account from this company.']);
                }
                $debits = $debits->plus($row['debit']);
                $credits = $credits->plus($row['credit']);
            }
            if ($debits->isZero() || ! $debits->isEqualTo($credits)) {
                throw ValidationException::withMessages(['entries' => 'The journal must contain non-zero entries and total debits must equal total credits.']);
            }

            $year = substr($date, 0, 4);
            $prefix = "MJ-{$year}-";
            $last = GlJournal::query()->where('company_id', $company->id)->where('number', 'like', $prefix.'%')->orderByDesc('number')->value('number');
            $sequence = is_string($last) ? ((int) substr($last, -5)) + 1 : 1;
            $journal = GlJournal::query()->create([
                'company_id' => $company->id, 'source_type' => 'manual_journal', 'number' => $prefix.str_pad((string) $sequence, 5, '0', STR_PAD_LEFT),
                'source_label' => $description, 'entry_date' => $date, 'total' => (string) $debits->toScale(4),
                'entry_count' => count($rows), 'posted_by' => $user->id, 'posted_at' => now(),
            ]);
            foreach ($rows as $row) {
                GlJournalLine::query()->create([
                    'company_id' => $company->id, 'journal_id' => $journal->id, 'account_id' => $row['account_id'],
                    'entry_date' => $date, 'debit' => (string) BigDecimal::of($row['debit'])->toScale(4),
                    'credit' => (string) BigDecimal::of($row['credit'])->toScale(4), 'memo' => $row['memo'] ?? $description,
                    'source_line_type' => 'manual_journal',
                ]);
            }
            ActivityLogger::record('accounting.manual_journal.posted', $journal, "Posted manual journal {$journal->number}.", ['line_count' => count($rows)]);

            return $journal;
        }, attempts: 3);
    }
}
