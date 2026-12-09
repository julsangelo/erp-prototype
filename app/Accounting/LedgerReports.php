<?php

namespace App\Accounting;

use App\Inventory\Enums\JournalStatus;
use App\Inventory\Journal\JournalSources;
use App\Models\AccountingJournalEntry;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournalLine;
use App\Models\InventoryJournalEntry;
use App\Models\PurchaseJournalEntry;
use Brick\Math\BigDecimal;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Read-only views over posted GL lines: the general ledger of one account (opening balance, lines with a running
 * balance, closing balance) and the trial balance as of a date (net balance per account, header subtotals, a
 * Difference that must be zero). Balances are debit minus credit; a negative balance is a credit balance.
 *
 * @phpstan-type LedgerLine array{id: int, date: string, journal: string, journal_id: int, source: array{label: string, href: string|null}, memo: string|null, debit: BigDecimal, credit: BigDecimal, balance: BigDecimal}
 * @phpstan-type TrialRow array{id: int, code: string, name: string, depth: int, is_header: bool, debit: BigDecimal, credit: BigDecimal}
 */
class LedgerReports
{
    public const int LINE_LIMIT = 2000;

    public function __construct(private readonly JournalSources $sources) {}

    /** Debit minus credit of an account's posted lines before a date (the opening balance of a period). */
    public function balanceBefore(GlAccount $account, CarbonInterface $date): BigDecimal
    {
        $row = GlJournalLine::query()->toBase()
            ->where('company_id', $account->company_id)
            ->where('gl_account_id', $account->id)
            ->whereDate('entry_date', '<', $date->toDateString())
            ->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')
            ->first();

        return BigDecimal::of((string) ($row->debit ?? '0'))->minus((string) ($row->credit ?? '0'));
    }

    /**
     * The account's lines from $from to $to with a running balance (at most LINE_LIMIT; $truncated says when more).
     *
     * @return array{opening: BigDecimal, lines: list<LedgerLine>, debit: BigDecimal, credit: BigDecimal, closing: BigDecimal, truncated: bool}
     */
    public function ledger(GlAccount $account, CarbonInterface $from, CarbonInterface $to, ?int $limit = self::LINE_LIMIT): array
    {
        $opening = $this->balanceBefore($account, $from);
        $query = GlJournalLine::query()
            ->with('journal')
            ->where('company_id', $account->company_id)
            ->where('gl_account_id', $account->id)
            ->whereDate('entry_date', '>=', $from->toDateString())
            ->whereDate('entry_date', '<=', $to->toDateString())
            ->orderBy('entry_date')
            ->orderBy('gl_journal_id')
            ->orderBy('id');
        $totals = (clone $query)->toBase()->reorder()->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')->first();
        $rows = $limit === null ? $query->get() : $query->limit($limit + 1)->get();
        $truncated = $limit !== null && $rows->count() > $limit;
        $rows = $truncated ? $rows->take($limit) : $rows;
        $links = $this->sources->sourceLinks($rows->map(fn (GlJournalLine $line): array => [$line->journal->source_type, $line->journal->source_id])->all());
        $balance = $opening;
        $lines = [];

        foreach ($rows as $line) {
            $balance = $balance->plus($line->debit)->minus($line->credit);
            $journal = $line->journal;
            $lines[] = [
                'id' => $line->id,
                'date' => $line->entry_date->toDateString(),
                'journal' => (string) ($journal->number ?? 'GL #'.$journal->id),
                'journal_id' => $journal->id,
                'source' => $links[$journal->source_type.'#'.$journal->source_id] ?? ['label' => (string) ($journal->source_label ?? '—'), 'href' => null],
                'memo' => $line->memo,
                'debit' => BigDecimal::of($line->debit),
                'credit' => BigDecimal::of($line->credit),
                'balance' => $balance,
            ];
        }

        $debit = BigDecimal::of((string) ($totals->debit ?? '0'));
        $credit = BigDecimal::of((string) ($totals->credit ?? '0'));

        return [
            'opening' => $opening,
            'lines' => $lines,
            'debit' => $debit,
            'credit' => $credit,
            'closing' => $opening->plus($debit)->minus($credit),
            'truncated' => $truncated,
        ];
    }

    /**
     * Trial balance as of a date: every account with posted lines (net balance in the debit or credit column) under
     * its headers (subtotals of their accounts), in code order.
     *
     * @return array{rows: list<TrialRow>, debit: BigDecimal, credit: BigDecimal, difference: BigDecimal}
     */
    public function trialBalance(CarbonInterface $asOf): array
    {
        $companyId = Company::current()->id;
        $sums = GlJournalLine::query()->toBase()
            ->where('company_id', $companyId)
            ->whereDate('entry_date', '<=', $asOf->toDateString())
            ->groupBy('gl_account_id')
            ->selectRaw('gl_account_id, sum(debit) as debit, sum(credit) as credit')
            ->get()
            ->keyBy('gl_account_id');
        $accounts = GlAccount::query()->where('company_id', $companyId)->orderBy('code')->get()->keyBy('id');
        /** @var array<int, BigDecimal> $net */
        $net = [];

        foreach ($sums as $accountId => $sum) {
            $net[(int) $accountId] = BigDecimal::of((string) $sum->debit)->minus((string) $sum->credit);
        }

        // Subtotal per header: the net of every account below it.
        /** @var array<int, BigDecimal> $subtotals */
        $subtotals = [];
        /** @var array<int, true> $shown */
        $shown = [];

        foreach ($net as $accountId => $balance) {
            $shown[$accountId] = true;
            $parentId = $accounts->get($accountId)?->parent_id;

            for ($depth = 0; $parentId !== null && $depth < 10; $depth++) {
                $subtotals[$parentId] = ($subtotals[$parentId] ?? BigDecimal::zero())->plus($balance);
                $shown[$parentId] = true;
                $parentId = $accounts->get($parentId)?->parent_id;
            }
        }

        $rows = [];
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();

        foreach ($accounts as $account) {
            if (! isset($shown[$account->id])) {
                continue;
            }

            $isHeaderRow = isset($subtotals[$account->id]) && ! isset($net[$account->id]);
            $balance = $isHeaderRow ? $subtotals[$account->id] : $net[$account->id];

            if (! $isHeaderRow) {
                // A header with lines of its own (posted before it became a header) still counts once.
                $debit = $balance->isPositive() ? $debit->plus($balance) : $debit;
                $credit = $balance->isNegative() ? $credit->plus($balance->negated()) : $credit;
            }

            $rows[] = [
                'id' => $account->id,
                'code' => $account->code,
                'name' => $account->name,
                'depth' => $this->depth($account, $accounts->all()),
                'is_header' => $isHeaderRow,
                'debit' => $balance->isPositive() ? $balance : BigDecimal::zero(),
                'credit' => $balance->isNegative() ? $balance->negated() : BigDecimal::zero(),
            ];
        }

        return ['rows' => $rows, 'debit' => $debit, 'credit' => $credit, 'difference' => $debit->minus($credit)];
    }

    /** Pending journal entries (all pair tables) dated on or before the date: not in the GL figures yet. */
    public function pendingCount(CarbonInterface $asOf): int
    {
        $companyId = Company::current()->id;
        $count = 0;

        foreach ([InventoryJournalEntry::class, PurchaseJournalEntry::class, AccountingJournalEntry::class] as $model) {
            $count += $model::query()
                ->where('company_id', $companyId)
                ->where('status', JournalStatus::Pending)
                ->whereDate('entry_date', '<=', $asOf->toDateString())
                ->count();
        }

        return $count;
    }

    /** Debit minus credit of every posted line of the company (zero when the ledger balances). */
    public function ledgerDifference(): BigDecimal
    {
        $row = DB::table('gl_journal_lines')->where('company_id', Company::current()->id)
            ->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')->first();

        return BigDecimal::of((string) ($row->debit ?? '0'))->minus((string) ($row->credit ?? '0'));
    }

    /** Net balance of an account over all posted lines. */
    public function balance(GlAccount $account): BigDecimal
    {
        $row = GlJournalLine::query()->toBase()->where('company_id', $account->company_id)->where('gl_account_id', $account->id)
            ->selectRaw('coalesce(sum(debit), 0) as debit, coalesce(sum(credit), 0) as credit')->first();

        return BigDecimal::of((string) ($row->debit ?? '0'))->minus((string) ($row->credit ?? '0'));
    }

    /** @param  array<int, GlAccount>  $accounts */
    private function depth(GlAccount $account, array $accounts): int
    {
        $depth = 0;
        $parentId = $account->parent_id;

        while ($parentId !== null && $depth < 10) {
            $depth++;
            $parentId = ($accounts[$parentId] ?? null)?->parent_id;
        }

        return $depth;
    }
}
