<?php

namespace App\Accounting;

use App\Accounting\Enums\ManualJournalKind;
use App\Accounting\Enums\ManualJournalStatus;
use App\Inventory\DocumentNumberer;
use App\Inventory\Journal\JournalService;
use App\Models\AccountingJournalEntry;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\ManualJournal;
use App\Models\ManualJournalLine;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * GL opening balances (OBJ-YYYY-NNNN): a grid of postable non-control accounts, each a debit or a credit balance
 * as of the day before go-live; the difference goes to opening balance equity (role opening_balance, 3900).
 * Control accounts get their opening balance from their own module and are refused here. Prepared by one user
 * (accounting.journals.create), posted by another (accounting.journals.post) through AccountingJournal; with the
 * built-in ledger the entries go straight on to the GL.
 *
 * @phpstan-type GridLine array{gl_account_id: int, debit: string, credit: string, memo?: string|null}
 */
class OpeningBalances
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly AccountingJournal $journal,
        private readonly JournalService $journals,
        private readonly DocumentNumberer $numberer,
    ) {}

    /** The equity account the difference goes to (opening_balance role, 3900 by default). */
    public function equityAccount(): GlAccount
    {
        return $this->chart->resolve('opening_balance')->account;
    }

    /**
     * Where a control account's opening balance comes from, or null for an account the grid takes.
     *
     * @param  array<int, list<string>>  $rolesByAccount  account id => mapped roles
     */
    public function controlSource(GlAccount $account, array $rolesByAccount): ?string
    {
        if (! $account->is_control) {
            return null;
        }

        $roles = $rolesByAccount[$account->id] ?? [];

        return match (true) {
            array_intersect($roles, ['inventory', 'wip', 'write_down_allowance']) !== [] || in_array(substr($account->code, 0, 3), ['114', '115', '116', '117'], true) => 'Inventory: stock opening balance (OB-)',
            in_array('ap', $roles, true) || in_array('supplier_advances', $roles, true) => 'Accounts payable: opening supplier bills',
            in_array('ar', $roles, true) => 'Sales: opening customer invoices',
            $account->code >= '1500' && $account->code < '1700' && strlen($account->code) === 4 => 'Asset register: asset import',
            default => 'Posted only by its module',
        };
    }

    /**
     * Grid rows: every postable account except the equity account, with the control source when greyed out.
     *
     * @return list<array{account: GlAccount, control: string|null}>
     */
    public function grid(): array
    {
        $companyId = $this->chart->companyId();
        $equity = $this->equityAccount();
        $rolesByAccount = $this->rolesByAccount($companyId);
        $rows = [];

        foreach (GlAccount::query()->where('company_id', $companyId)->orderBy('code')->get() as $account) {
            if (! $account->isPostable() || $account->id === $equity->id) {
                continue;
            }

            $rows[] = ['account' => $account, 'control' => $this->controlSource($account, $rolesByAccount)];
        }

        return $rows;
    }

    /** Draft opening-balance journal being prepared, if any. */
    public function draft(): ?ManualJournal
    {
        return ManualJournal::query()
            ->where('company_id', Company::current()->id)
            ->where('kind', ManualJournalKind::Opening)
            ->where('status', ManualJournalStatus::Draft)
            ->latest('id')
            ->first();
    }

    /**
     * Saves the draft (creates it, numbered OBJ-YYYY-NNNN, when $journal is null). As-of = the day before go-live.
     *
     * @param  list<GridLine>  $lines
     */
    public function save(?ManualJournal $journal, CarbonImmutable $goLive, array $lines, ?string $memo, User $by): ManualJournal
    {
        return DB::transaction(function () use ($journal, $goLive, $lines, $memo, $by): ManualJournal {
            $companyId = $this->chart->companyId();
            $asOf = $goLive->subDay();

            if ($journal === null && $this->draft() !== null) {
                throw new AccountingException('An opening balance journal is already being prepared. Open the draft instead.', 'journal');
            }

            if ($journal !== null) {
                $journal = ManualJournal::query()->whereKey($journal->id)->lockForUpdate()->firstOrFail();

                if ($journal->status !== ManualJournalStatus::Draft) {
                    throw new AccountingException("{$journal->number} is already posted and can no longer be changed.", 'journal');
                }
            }

            $prepared = $this->prepareLines($lines);
            $isNew = $journal === null;
            $journal ??= new ManualJournal([
                'kind' => ManualJournalKind::Opening,
                'number' => $this->numberer->nextForPrefix(ManualJournalKind::Opening->prefix(), $companyId, $asOf->year),
                'status' => ManualJournalStatus::Draft,
                'created_by' => $by->id,
            ]);
            $journal->company_id = $companyId;
            $journal->entry_date = $asOf;
            $journal->memo = $memo !== null && trim($memo) !== '' ? mb_substr(trim($memo), 0, 250) : null;
            $journal->updated_by = $by->id;
            $journal->save();

            ManualJournalLine::query()->where('manual_journal_id', $journal->id)->delete();

            foreach ($prepared as $index => $line) {
                ManualJournalLine::query()->create([
                    'manual_journal_id' => $journal->id,
                    'line_no' => $index + 1,
                    'gl_account_id' => $line['account']->id,
                    'debit' => (string) $line['debit'],
                    'credit' => (string) $line['credit'],
                    'memo' => $line['memo'],
                ]);
            }

            ActivityLogger::record($isNew ? 'accounting.opening_balances.prepared' : 'accounting.opening_balances.updated', $journal, ($isNew ? 'Prepared ' : 'Updated ')."GL opening balances {$journal->number} as of {$asOf->format('d M Y')}.");

            return $journal->refresh();
        }, attempts: 3);
    }

    /** Discards a draft (nothing was posted). */
    public function discard(ManualJournal $journal): void
    {
        DB::transaction(function () use ($journal): void {
            $locked = ManualJournal::query()->whereKey($journal->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== ManualJournalStatus::Draft) {
                throw new AccountingException("{$locked->number} is already posted and cannot be discarded.", 'journal');
            }

            ActivityLogger::record('accounting.opening_balances.discarded', $locked, "Discarded the draft GL opening balances {$locked->number}.");
            ManualJournalLine::query()->where('manual_journal_id', $locked->id)->delete();
            $locked->delete();
        }, attempts: 3);
    }

    /**
     * Posts the journal: each debit balance Dr account / Cr equity, each credit balance Dr equity / Cr account, dated
     * the as-of date. Never by the user who prepared or last changed it.
     */
    public function post(ManualJournal $journal, User $by): ManualJournal
    {
        return DB::transaction(function () use ($journal, $by): ManualJournal {
            $journal = ManualJournal::query()->whereKey($journal->id)->lockForUpdate()->firstOrFail();

            if ($journal->status !== ManualJournalStatus::Draft) {
                throw new AccountingException("{$journal->number} is already posted.", 'journal');
            }

            if ($journal->created_by === $by->id || $journal->updated_by === $by->id) {
                throw new AccountingException('You prepared this journal, so someone else must post it.', 'journal');
            }

            $lines = $journal->lines()->with('account')->get();

            if ($lines->isEmpty()) {
                throw new AccountingException('Enter at least one opening balance before posting.', 'journal');
            }

            $equity = $this->equityAccount();
            $rolesByAccount = $this->rolesByAccount($journal->company_id);
            $entries = [];

            foreach ($lines as $line) {
                $account = $line->account;
                $this->assertGridAccount($account, $equity, $rolesByAccount);
                $debit = BigDecimal::of($line->debit);
                $credit = BigDecimal::of($line->credit);
                $memo = $line->memo ?? "Opening balance {$account->code}";
                $entries[] = $debit->isPositive()
                    ? ['debit' => $account, 'credit' => $equity, 'amount' => $debit, 'memo' => $memo]
                    : ['debit' => $equity, 'credit' => $account, 'amount' => $credit, 'memo' => $memo];
            }

            $recorded = $this->journal->record(ManualJournal::SOURCE_TYPE, $journal->id, $journal->entry_date->toImmutable(), $entries, ManualJournal::SOURCE_TYPE.':'.$journal->id.':post', $by);

            $journal->status = ManualJournalStatus::Posted;
            $journal->posted_by = $by->id;
            $journal->posted_at = now();
            $journal->save();
            ActivityLogger::record('accounting.opening_balances.posted', $journal, "Posted GL opening balances {$journal->number}.");

            if (JournalService::glEnabled()) {
                $this->journals->postToGl($by, ['accounting' => array_values(array_map(fn (AccountingJournalEntry $entry): int => $entry->id, $recorded->all()))], JournalService::emptyFilters());
            }

            return $journal;
        }, attempts: 3);
    }

    /**
     * Debit total, credit total and the difference that goes to the equity account (positive: a credit to equity).
     *
     * @return array{debit: BigDecimal, credit: BigDecimal, difference: BigDecimal}
     */
    public function totals(ManualJournal $journal): array
    {
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();

        foreach ($journal->lines as $line) {
            $debit = $debit->plus($line->debit);
            $credit = $credit->plus($line->credit);
        }

        return ['debit' => $debit, 'credit' => $credit, 'difference' => $debit->minus($credit)];
    }

    /**
     * @param  list<GridLine>  $lines
     * @return list<array{account: GlAccount, debit: BigDecimal, credit: BigDecimal, memo: string|null}>
     */
    private function prepareLines(array $lines): array
    {
        $companyId = $this->chart->companyId();
        $equity = $this->equityAccount();
        $rolesByAccount = $this->rolesByAccount($companyId);
        $accounts = GlAccount::query()->where('company_id', $companyId)->whereIn('id', array_map(fn (array $line): int => (int) $line['gl_account_id'], $lines))->get()->keyBy('id');
        $prepared = [];
        $seen = [];

        foreach ($lines as $index => $line) {
            $debit = $this->money($line['debit'], "lines.{$index}.debit");
            $credit = $this->money($line['credit'], "lines.{$index}.credit");

            if ($debit->isZero() && $credit->isZero()) {
                continue;
            }

            $account = $accounts->get((int) $line['gl_account_id']);

            if (! $account instanceof GlAccount) {
                throw new AccountingException('Choose an account from the chart of accounts.', "lines.{$index}.gl_account_id");
            }

            if ($debit->isPositive() && $credit->isPositive()) {
                throw new AccountingException("Enter a debit or a credit for {$account->code}, not both.", "lines.{$index}.debit");
            }

            if (isset($seen[$account->id])) {
                throw new AccountingException("Account {$account->code} appears twice. Enter one balance per account.", "lines.{$index}.gl_account_id");
            }

            $this->assertGridAccount($account, $equity, $rolesByAccount, "lines.{$index}.gl_account_id");
            $seen[$account->id] = true;
            $memo = $line['memo'] ?? null;
            $prepared[] = ['account' => $account, 'debit' => $debit, 'credit' => $credit, 'memo' => is_string($memo) && trim($memo) !== '' ? mb_substr(trim($memo), 0, 250) : null];
        }

        if ($prepared === []) {
            throw new AccountingException('Enter at least one opening balance.', 'lines');
        }

        return $prepared;
    }

    /** @param  array<int, list<string>>  $rolesByAccount */
    private function assertGridAccount(GlAccount $account, GlAccount $equity, array $rolesByAccount, string $field = 'journal'): void
    {
        if (($source = $this->controlSource($account, $rolesByAccount)) !== null) {
            throw new AccountingException("Account {$account->code} is a control account. Its opening balance comes from {$source}.", $field);
        }

        if ($account->id === $equity->id) {
            throw new AccountingException("Account {$account->code} takes the difference; leave it out of the grid.", $field);
        }

        if (! $account->isPostable()) {
            throw AccountingException::notReady($account->code, $field);
        }
    }

    private function money(mixed $value, string $field): BigDecimal
    {
        $text = is_string($value) ? str_replace(',', '', trim($value)) : (is_int($value) ? (string) $value : '');

        if ($text === '') {
            return BigDecimal::zero();
        }

        if (preg_match('/^\d{1,14}(\.\d{1,4})?$/', $text) !== 1) {
            throw new AccountingException('Enter the balance as a positive amount, e.g. 1250.00.', $field);
        }

        return BigDecimal::of($text)->toScale(4, RoundingMode::HalfUp);
    }

    /** @return array<int, list<string>> account id => roles mapped to it (any scope) */
    private function rolesByAccount(int $companyId): array
    {
        $roles = [];

        foreach (AccountRoleMapping::query()->where('company_id', $companyId)->get(['role', 'gl_account_id']) as $mapping) {
            $roles[$mapping->gl_account_id][] = $mapping->role;
        }

        return $roles;
    }
}
