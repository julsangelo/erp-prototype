<?php

namespace App\Inventory\Journal;

use App\Accounting\AccountingException;
use App\Accounting\AccountingSources;
use App\Accounting\BooksLock;
use App\Accounting\Enums\LedgerMode;
use App\Inventory\DocumentNumberer;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Format;
use App\Models\AccountingJournalEntry;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\GlJournalLine;
use App\Models\InventoryJournalEntry;
use App\Models\JournalExportBatch;
use App\Models\ProductionOrder;
use App\Models\PurchaseJournalEntry;
use App\Models\StockDocument;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Hands journal entries of the three pair tables (inventory, purchasing, accounting) over to accounting:
 * - "Post to GL" (only when the ledger is the built-in one) groups pending entries per source document into one
 *   balanced gl_journals row (GL-YYYY-NNNN, with its period) with one debit and one credit gl_journal_lines row per
 *   entry, and marks them posted; every account must be ready (active, not a header) and every date open;
 * - "Export CSV" puts pending entries in an export batch and marks them exported.
 * Both are final; amounts and accounts never change, and an entry is either posted or exported, never both.
 * Pending rows are locked (inventory, purchasing, accounting, by id) so concurrent hand-overs never take a row twice.
 *
 * Filters carry `kinds`: the pair tables the user may see (purchasing needs purchasing.prices.view).
 *
 * @phpstan-type JournalFilters array{status: string, from: string, to: string, search: string, source?: string, kinds?: list<string>}
 * @phpstan-type Entry InventoryJournalEntry|PurchaseJournalEntry|AccountingJournalEntry
 */
class JournalService
{
    public const string SOURCE_INVENTORY = 'inventory';

    public const string SOURCE_PURCHASING = 'purchasing';

    public const string SOURCE_ACCOUNTING = 'accounting';

    /** Pair tables in lock order. */
    public const array KINDS = [self::SOURCE_INVENTORY, self::SOURCE_PURCHASING, self::SOURCE_ACCOUNTING];

    public function __construct(
        private readonly JournalSources $sources,
        private readonly DocumentNumberer $numberer,
        private readonly BooksLock $books,
    ) {}

    /**
     * "Post to GL" follows the ledger mode (built-in ledger). INVENTORY_GL_DRIVER stays as an override for tests:
     * "database" switches it on, "none" off.
     */
    public static function glEnabled(): bool
    {
        $driver = config('inventory.gl_driver');

        if (is_string($driver) && $driver !== '') {
            return $driver !== 'none';
        }

        return AccountingSetting::current()->ledger_mode === LedgerMode::BuiltIn;
    }

    /** @return JournalFilters every pending-or-not entry of every kind, no other filter */
    public static function emptyFilters(): array
    {
        return ['status' => '', 'from' => '', 'to' => '', 'search' => '', 'source' => '', 'kinds' => self::KINDS];
    }

    /** @return class-string<InventoryJournalEntry|PurchaseJournalEntry|AccountingJournalEntry> */
    public static function modelOf(string $kind): string
    {
        return match ($kind) {
            self::SOURCE_INVENTORY => InventoryJournalEntry::class,
            self::SOURCE_PURCHASING => PurchaseJournalEntry::class,
            self::SOURCE_ACCOUNTING => AccountingJournalEntry::class,
            default => throw new \InvalidArgumentException("Unknown journal kind [{$kind}]."),
        };
    }

    /**
     * Source filter options of the accounting table: one per registered group (Payables, Assets, Manual, …).
     *
     * @return array<string, string> value => label
     */
    public static function accountingSources(): array
    {
        $options = [];

        foreach (AccountingSources::groups() as $group) {
            $options[mb_strtolower($group)] = $group;
        }

        ksort($options);

        return $options;
    }

    /**
     * Entries of every visible pair table as one list (kind, id, entry_date, codes, amount, memo, status), filtered.
     *
     * @param  JournalFilters  $filters
     */
    public function listing(array $filters): QueryBuilder
    {
        $union = null;

        foreach ($this->kinds($filters) as $kind) {
            $query = $this->queryFor($kind, $filters)->toBase()
                ->select(['id', 'entry_date', 'debit_account', 'credit_account', 'amount', 'memo', 'status'])
                ->selectRaw(match ($kind) {
                    self::SOURCE_INVENTORY => "'inventory' as kind",
                    self::SOURCE_PURCHASING => "'purchasing' as kind",
                    default => "'accounting' as kind",
                });
            $union = $union === null ? $query : $union->unionAll($query);
        }

        return DB::query()->fromSub($union ?? $this->query($filters)->toBase()->whereRaw('1 = 0')->select(['id', 'entry_date', 'debit_account', 'credit_account', 'amount', 'memo', 'status'])->selectRaw("'inventory' as kind"), 'j');
    }

    /**
     * @param  JournalFilters  $filters
     * @return Builder<InventoryJournalEntry>|Builder<PurchaseJournalEntry>|Builder<AccountingJournalEntry>
     */
    public function queryFor(string $kind, array $filters): Builder
    {
        return match ($kind) {
            self::SOURCE_INVENTORY => $this->query($filters),
            self::SOURCE_PURCHASING => $this->purchaseQuery($filters),
            default => $this->accountingQuery($filters),
        };
    }

    /**
     * Pending entries of the visible kinds matching the filters (the ones a filter-wide hand-over takes).
     *
     * @param  JournalFilters  $filters
     */
    public function pendingCount(array $filters): int
    {
        $count = 0;

        foreach ($this->kinds($filters) as $kind) {
            $count += $this->queryFor($kind, [...$filters, 'status' => JournalStatus::Pending->value])->count();
        }

        return $count;
    }

    /**
     * @param  JournalFilters  $filters
     * @return Builder<PurchaseJournalEntry>
     */
    public function purchaseQuery(array $filters): Builder
    {
        return $this->filtered(PurchaseJournalEntry::query(), $filters, self::SOURCE_PURCHASING);
    }

    /**
     * @param  JournalFilters  $filters
     * @return Builder<AccountingJournalEntry>
     */
    public function accountingQuery(array $filters): Builder
    {
        $query = $this->filtered(AccountingJournalEntry::query(), $filters, self::SOURCE_ACCOUNTING);
        $source = $filters['source'] ?? '';

        if ($source !== '' && array_key_exists($source, self::accountingSources())) {
            $query->whereIn('source_type', AccountingSources::typesOf(self::accountingSources()[$source]));
        }

        return $query;
    }

    /**
     * Inventory entries. A source filter other than Inventory selects none.
     *
     * @param  JournalFilters  $filters
     * @return Builder<InventoryJournalEntry>
     */
    public function query(array $filters): Builder
    {
        $search = $filters['search'];

        return $this->filtered(InventoryJournalEntry::query(), [...$filters, 'search' => ''], self::SOURCE_INVENTORY)
            ->when($search !== '', fn (Builder $query) => $query->where(function (Builder $inner) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $inner->where('memo', 'like', $like)
                    ->orWhere('debit_account', $search)
                    ->orWhere('credit_account', $search)
                    ->orWhereHas('document', fn (Builder $document) => $document->where('number', 'like', $like))
                    ->orWhereHas('productionOrder', fn (Builder $order) => $order->where('number', 'like', $like));
            }));
    }

    /**
     * Debit and credit totals per account for the filtered entries.
     *
     * @param  JournalFilters  $filters
     * @return list<array{code: string, debit: BigDecimal, credit: BigDecimal}>
     */
    public function totalsByAccount(array $filters): array
    {
        $totals = [];

        foreach (['debit_account' => 'debit', 'credit_account' => 'credit'] as $column => $side) {
            $rows = $this->listing($filters)->groupBy($column)->selectRaw("{$column} as code, sum(amount) as total")->get();

            foreach ($rows as $row) {
                $code = (string) $row->code;
                $totals[$code] ??= ['code' => $code, 'debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero()];
                $totals[$code][$side] = $totals[$code][$side]->plus((string) $row->total);
            }
        }

        ksort($totals, SORT_STRING);

        return array_values($totals);
    }

    /**
     * Post pending entries (the given ids per kind, or every pending entry of the visible kinds matching the filters)
     * to the GL: one gl_journals row per source document with its lines. Returns the journals created.
     *
     * @param  array<string, list<int>>  $ids  kind => entry ids
     * @param  JournalFilters  $filters
     * @return list<GlJournal>
     */
    public function postToGl(User $user, array $ids, array $filters): array
    {
        if (! self::glEnabled()) {
            throw new StockRuleException('The ledger is set to external accounting software. Export the entries as CSV instead, or switch to the built-in general ledger in Accounting settings.', 'journals');
        }

        return DB::transaction(function () use ($user, $ids, $filters): array {
            $locked = $this->lockPending($ids, $filters);
            $entries = $this->flatten($locked);
            $this->assertOpen($entries);
            $accounts = $this->readyAccounts($entries);
            $labels = $this->labels($locked);
            $groups = [];

            foreach ($entries as [$kind, $entry]) {
                [$type, $id] = $this->groupKey($kind, $entry);
                $groups["{$type}#{$id}"][] = [$kind, $entry];
            }

            $journals = [];
            $now = now();
            $companyId = Company::current()->id;

            foreach ($groups as $group) {
                [$firstKind, $first] = $group[0];
                [$type, $sourceId] = $this->groupKey($firstKind, $first);
                $total = BigDecimal::zero();
                $date = '';

                foreach ($group as [, $entry]) {
                    $total = $total->plus($entry->amount);
                    $date = max($date, $entry->entry_date->toDateString());
                }

                $day = CarbonImmutable::parse($date);
                $journal = GlJournal::query()->create([
                    'company_id' => $companyId,
                    'number' => $this->numberer->nextForPrefix('GL', $companyId, $day->year),
                    'source_type' => $type,
                    'source_id' => $sourceId,
                    'source_label' => $labels["{$firstKind}#{$first->id}"]['label'] ?? null,
                    'entry_date' => $date,
                    'period' => $day->format('Y-m'),
                    'total' => (string) $total->toScale(4),
                    'entry_count' => count($group),
                    'posted_by' => $user->id,
                    'posted_at' => $now,
                ]);
                $lines = [];

                foreach ($group as [$kind, $entry]) {
                    foreach (['debit', 'credit'] as $side) {
                        $lines[] = [
                            'company_id' => $companyId,
                            'gl_journal_id' => $journal->id,
                            'gl_account_id' => $accounts[(string) $entry->getAttribute("{$side}_account")]->id,
                            'entry_date' => $entry->entry_date->toDateString(),
                            'debit' => $side === 'debit' ? (string) $entry->amount : '0',
                            'credit' => $side === 'credit' ? (string) $entry->amount : '0',
                            'memo' => $entry->memo,
                            'source_entry_type' => $kind,
                            'source_entry_id' => $entry->id,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ];
                    }
                }

                foreach (array_chunk($lines, 200) as $chunk) {
                    GlJournalLine::query()->insert($chunk);
                }

                foreach (self::KINDS as $kind) {
                    $keys = array_map(fn (array $pair): int => $pair[1]->id, array_values(array_filter($group, fn (array $pair): bool => $pair[0] === $kind)));

                    if ($keys !== []) {
                        self::modelOf($kind)::query()->whereIn('id', $keys)->where('status', JournalStatus::Pending)
                            ->update(['status' => JournalStatus::Posted, 'gl_journal_id' => $journal->id, 'updated_at' => $now]);
                    }
                }

                $journals[] = $journal;
            }

            ActivityLogger::record('accounting.journals.posted', null, 'Posted '.count($entries).' journal entries to the GL in '.count($journals).' journal(s).', [
                'gl_journal_ids' => array_map(fn (GlJournal $journal): int => $journal->id, $journals),
            ]);

            return $journals;
        }, attempts: 3);
    }

    /**
     * Export pending entries (the given ids per kind, or every pending entry of the visible kinds matching the
     * filters) as one batch.
     *
     * @param  array<string, list<int>>  $ids
     * @param  JournalFilters  $filters
     */
    public function export(User $user, array $ids, array $filters): JournalExportBatch
    {
        return DB::transaction(function () use ($user, $ids, $filters): JournalExportBatch {
            $locked = $this->lockPending($ids, $filters);
            $entries = $this->flatten($locked);
            $company = Company::current();
            $now = now();
            $total = array_reduce($entries, fn (BigDecimal $sum, array $pair): BigDecimal => $sum->plus($pair[1]->amount), BigDecimal::zero());
            $batch = JournalExportBatch::query()->create([
                'company_id' => $company->id,
                'number' => $this->numberer->nextForPrefix('JX', $company->id, CarbonImmutable::today()->year),
                'filters' => array_filter($ids) === [] ? array_diff_key($filters, ['kinds' => true]) : ['ids' => $ids],
                'entry_count' => count($entries),
                'total' => (string) $total->toScale(4),
                'exported_by' => $user->id,
                'exported_at' => $now,
            ]);

            foreach ($locked as $kind => $rows) {
                self::modelOf($kind)::query()
                    ->whereIn('id', $rows->modelKeys())
                    ->where('status', JournalStatus::Pending)
                    ->update(['status' => JournalStatus::Exported, 'export_batch_id' => $batch->id, 'exported_at' => $now, 'updated_at' => $now]);
            }

            ActivityLogger::record('accounting.journals.exported', $batch, 'Exported '.count($entries)." journal entries as {$batch->number} (".Format::money($total).').');

            return $batch;
        }, attempts: 3);
    }

    /**
     * CSV rows of a batch (header first), entries of every pair table by date. Text that a spreadsheet could
     * evaluate is neutralised.
     *
     * @return list<list<string>>
     */
    public function csvRows(JournalExportBatch $batch): array
    {
        $locked = [];

        foreach (self::KINDS as $kind) {
            $locked[$kind] = self::modelOf($kind)::query()->where('export_batch_id', $batch->id)->orderBy('entry_date')->orderBy('id')->get();
        }

        $labels = $this->labels($locked);
        $entries = $this->flatten($locked);
        usort($entries, fn (array $a, array $b): int => [$a[1]->entry_date->toDateString(), array_search($a[0], self::KINDS, true), $a[1]->id] <=> [$b[1]->entry_date->toDateString(), array_search($b[0], self::KINDS, true), $b[1]->id]);
        $codes = [];

        foreach ($entries as [, $entry]) {
            $codes[] = (string) $entry->debit_account;
            $codes[] = (string) $entry->credit_account;
        }

        $names = $this->sources->accountNames($codes);
        $rows = [['Batch', 'Entry', 'Date', 'Source', 'Debit account', 'Debit name', 'Credit account', 'Credit name', 'Amount', 'Memo']];

        foreach ($entries as [$kind, $entry]) {
            $rows[] = array_map($this->neutralise(...), [
                $batch->number,
                $kind === self::SOURCE_INVENTORY ? (string) $entry->id : strtoupper(substr($kind, 0, 1)).$entry->id,
                $entry->entry_date->toDateString(),
                $labels["{$kind}#{$entry->id}"]['label'] ?? '',
                $entry->debit_account,
                $names[$entry->debit_account] ?? '',
                $entry->credit_account,
                $names[$entry->credit_account] ?? '',
                (string) BigDecimal::of($entry->amount)->toScale(2, RoundingMode::HalfUp),
                (string) $entry->memo,
            ]);
        }

        return $rows;
    }

    /**
     * Source label and link per entry, keyed "kind#id".
     *
     * @param  array<string, iterable<Model>>  $byKind
     * @return array<string, array{label: string, href: string|null}>
     */
    public function labels(array $byKind): array
    {
        $labels = [];

        foreach ($byKind as $kind => $entries) {
            $list = is_array($entries) ? $entries : iterator_to_array($entries, false);

            $found = match ($kind) {
                self::SOURCE_INVENTORY => $this->sources->labels(array_filter($list, fn ($entry): bool => $entry instanceof InventoryJournalEntry)),
                self::SOURCE_PURCHASING => $this->sources->purchaseLabels(array_filter($list, fn ($entry): bool => $entry instanceof PurchaseJournalEntry)),
                default => $this->accountingLabels(array_values($list)),
            };

            foreach ($found as $id => $label) {
                $labels["{$kind}#{$id}"] = $label;
            }
        }

        return $labels;
    }

    /**
     * @param  list<Model>  $entries
     * @return array<int, array{label: string, href: string|null}>
     */
    private function accountingLabels(array $entries): array
    {
        $described = AccountingSources::describe(array_map(fn (Model $entry): array => [(string) $entry->getAttribute('source_type'), (int) $entry->getAttribute('source_id')], $entries));
        $labels = [];

        foreach ($entries as $entry) {
            $labels[(int) $entry->getKey()] = $described[$entry->getAttribute('source_type').'#'.$entry->getAttribute('source_id')] ?? ['label' => '—', 'href' => null];
        }

        return $labels;
    }

    /** @return array{0: string, 1: int|null} morph type and id used to group entries into one GL journal */
    private function groupKey(string $kind, Model $entry): array
    {
        if ($entry instanceof InventoryJournalEntry) {
            return $this->sources->groupKey($entry);
        }

        return [(string) $entry->getAttribute('source_type'), (int) $entry->getAttribute('source_id')];
    }

    /**
     * Every entry date must be in an open period.
     *
     * @param  list<array{0: string, 1: InventoryJournalEntry|PurchaseJournalEntry|AccountingJournalEntry}>  $entries
     */
    private function assertOpen(array $entries): void
    {
        $earliest = null;

        foreach ($entries as [, $entry]) {
            $day = $entry->entry_date->toDateString();
            $earliest = $earliest === null || $day < $earliest ? $day : $earliest;
        }

        if ($earliest !== null) {
            $this->books->assertOpen(CarbonImmutable::parse($earliest), 'journals');
        }
    }

    /**
     * Every account of the entries must be in the chart, active and not a header. Needs-review accounts (codes
     * found in old journals) wait until someone reviews them.
     *
     * @param  list<array{0: string, 1: InventoryJournalEntry|PurchaseJournalEntry|AccountingJournalEntry}>  $entries
     * @return array<string, GlAccount> code => account
     */
    private function readyAccounts(array $entries): array
    {
        $codes = [];

        foreach ($entries as [, $entry]) {
            $codes[(string) $entry->debit_account] = true;
            $codes[(string) $entry->credit_account] = true;
        }

        $found = GlAccount::query()->where('company_id', Company::current()->id)->whereIn('code', array_map('strval', array_keys($codes)))->get()->keyBy('code');
        $accounts = [];

        foreach (array_keys($codes) as $code) {
            $account = $found->get((string) $code);

            if (! $account instanceof GlAccount || ! $account->isPostable()) {
                throw AccountingException::notReady((string) $code);
            }

            $accounts[(string) $code] = $account;
        }

        return $accounts;
    }

    /**
     * @param  array<string, Collection<int, InventoryJournalEntry>|Collection<int, PurchaseJournalEntry>|Collection<int, AccountingJournalEntry>>  $locked
     * @return list<array{0: string, 1: InventoryJournalEntry|PurchaseJournalEntry|AccountingJournalEntry}>
     */
    private function flatten(array $locked): array
    {
        $entries = [];

        foreach ($locked as $kind => $rows) {
            foreach ($rows as $row) {
                $entries[] = [$kind, $row];
            }
        }

        return $entries;
    }

    /**
     * Locks the pending entries to hand over, table by table in a fixed order.
     *
     * @param  array<string, list<int>>  $ids
     * @param  JournalFilters  $filters
     * @return array<string, Collection<int, InventoryJournalEntry>|Collection<int, PurchaseJournalEntry>|Collection<int, AccountingJournalEntry>>
     */
    private function lockPending(array $ids, array $filters): array
    {
        $selected = array_filter($ids, fn (array $list): bool => $list !== []);
        $locked = [];
        $companyId = Company::current()->id;

        foreach (self::KINDS as $kind) {
            if ($selected !== []) {
                $wanted = array_values(array_unique($selected[$kind] ?? []));

                if ($wanted === []) {
                    continue;
                }

                if (! in_array($kind, $this->kinds($filters), true)) {
                    throw new StockRuleException('Some selected entries are not available to you. Refresh the list and try again.', 'journals');
                }

                $rows = self::modelOf($kind)::query()->where('company_id', $companyId)->whereIn('id', $wanted)->orderBy('id')->lockForUpdate()->get();

                if ($rows->count() !== count($wanted) || $rows->contains(fn (Model $entry): bool => $entry->getAttribute('status') !== JournalStatus::Pending)) {
                    throw new StockRuleException('Some selected entries are already posted or exported. Refresh the list and try again.', 'journals');
                }
            } elseif (in_array($kind, $this->kinds($filters), true)) {
                $rows = $this->queryFor($kind, [...$filters, 'status' => JournalStatus::Pending->value])->orderBy('id')->lockForUpdate()->get();
            } else {
                continue;
            }

            if ($rows->isNotEmpty()) {
                $locked[$kind] = $rows;
            }
        }

        if ($locked === []) {
            throw new StockRuleException('There are no pending entries to hand over.', 'journals');
        }

        return $locked;
    }

    /**
     * Visible pair tables narrowed by the Source filter.
     *
     * @param  JournalFilters  $filters
     * @return list<string>
     */
    private function kinds(array $filters): array
    {
        $kinds = $filters['kinds'] ?? self::KINDS;
        $source = $filters['source'] ?? '';

        return array_values(array_filter($kinds, fn (string $kind): bool => match ($source) {
            '' => true,
            self::SOURCE_INVENTORY, self::SOURCE_PURCHASING => $kind === $source,
            default => $kind === self::SOURCE_ACCOUNTING,
        }));
    }

    /**
     * Status, date and text filters shared by the pair tables; none when the Source filter excludes the table.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @param  JournalFilters  $filters
     * @return Builder<TModel>
     */
    private function filtered(Builder $query, array $filters, string $kind): Builder
    {
        $search = $filters['search'];

        return $query
            ->where('company_id', Company::current()->id)
            ->when(! in_array($kind, $this->kinds($filters), true), fn (Builder $inner) => $inner->whereRaw('1 = 0'))
            ->when($filters['status'] !== '', fn (Builder $inner) => $inner->where('status', $filters['status']))
            ->when($filters['from'] !== '', fn (Builder $inner) => $inner->whereDate('entry_date', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn (Builder $inner) => $inner->whereDate('entry_date', '<=', $filters['to']))
            ->when($search !== '', fn (Builder $inner) => $inner->where(function (Builder $nested) use ($search): void {
                $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%';
                $nested->where('memo', 'like', $like)
                    ->orWhere('debit_account', $search)
                    ->orWhere('credit_account', $search);
            }));
    }

    private function neutralise(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 && ! is_numeric($value) ? "'".$value : $value;
    }

    /** Morph classes the grouping uses for stock documents and production orders. */
    public static function documentMorph(): string
    {
        return (new StockDocument)->getMorphClass();
    }

    public static function orderMorph(): string
    {
        return (new ProductionOrder)->getMorphClass();
    }
}
