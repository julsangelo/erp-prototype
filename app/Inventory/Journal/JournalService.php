<?php

namespace App\Inventory\Journal;

use App\Inventory\Enums\JournalStatus;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\GlJournal;
use App\Models\InventoryJournalEntry;
use App\Models\JournalExportBatch;
use App\Models\ProductionOrder;
use App\Models\StockDocument;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Hands inventory journal entries over to accounting:
 * - "Post to GL" (only when config('inventory.gl_driver') is set) groups pending entries per source document into
 *   one balanced gl_journals row and marks them posted;
 * - "Export CSV" puts pending entries in an export batch and marks them exported.
 * Both are final; amounts and accounts never change.
 *
 * @phpstan-type JournalFilters array{status: string, from: string, to: string, search: string}
 */
class JournalService
{
    public function __construct(private readonly JournalSources $sources) {}

    public static function glEnabled(): bool
    {
        $driver = config('inventory.gl_driver');

        return is_string($driver) && $driver !== '';
    }

    /**
     * @param  JournalFilters  $filters
     * @return Builder<InventoryJournalEntry>
     */
    public function query(array $filters): Builder
    {
        $search = $filters['search'];

        return InventoryJournalEntry::query()
            ->where('company_id', Company::current()->id)
            ->when($filters['status'] !== '', fn (Builder $query) => $query->where('status', $filters['status']))
            ->when($filters['from'] !== '', fn (Builder $query) => $query->whereDate('entry_date', '>=', $filters['from']))
            ->when($filters['to'] !== '', fn (Builder $query) => $query->whereDate('entry_date', '<=', $filters['to']))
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
            $rows = $this->query($filters)->reorder()->groupBy($column)->selectRaw("{$column} as code, sum(amount) as total")->toBase()->get();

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
     * Post pending entries (the given ids, or every pending entry matching the filters) to the GL:
     * one gl_journals row per source document. Returns the journals created.
     *
     * @param  list<int>  $ids
     * @param  JournalFilters  $filters
     * @return list<GlJournal>
     */
    public function postToGl(User $user, array $ids, array $filters): array
    {
        if (! self::glEnabled()) {
            throw new StockRuleException('There is no general ledger module yet. Export the entries as CSV instead.', 'journals');
        }

        return DB::transaction(function () use ($user, $ids, $filters): array {
            $entries = $this->lockPending($ids, $filters);
            $groups = [];

            foreach ($entries as $entry) {
                [$type, $id] = $this->sources->groupKey($entry);
                $groups["{$type}#{$id}"][] = $entry;
            }

            $labels = $this->sources->labels($entries);
            $journals = [];
            $now = now();

            foreach ($groups as $group) {
                $first = $group[0];
                [$type, $sourceId] = $this->sources->groupKey($first);
                $total = array_reduce($group, fn (BigDecimal $sum, InventoryJournalEntry $entry): BigDecimal => $sum->plus($entry->amount), BigDecimal::zero());
                $journal = GlJournal::query()->create([
                    'company_id' => $first->company_id,
                    'source_type' => $type,
                    'source_id' => $sourceId,
                    'source_label' => $labels[$first->id]['label'] ?? null,
                    'entry_date' => max(array_map(fn (InventoryJournalEntry $entry): string => $entry->entry_date->toDateString(), $group)),
                    'total' => (string) $total->toScale(4),
                    'entry_count' => count($group),
                    'posted_by' => $user->id,
                    'posted_at' => $now,
                ]);

                InventoryJournalEntry::query()
                    ->whereIn('id', array_map(fn (InventoryJournalEntry $entry): int => $entry->id, $group))
                    ->where('status', JournalStatus::Pending)
                    ->update(['status' => JournalStatus::Posted, 'gl_journal_id' => $journal->id, 'updated_at' => $now]);
                $journals[] = $journal;
            }

            ActivityLogger::record('accounting.journals.posted', null, 'Posted '.count($entries).' journal entries to the GL in '.count($journals).' journal(s).', [
                'gl_journal_ids' => array_map(fn (GlJournal $journal): int => $journal->id, $journals),
            ]);

            return $journals;
        }, attempts: 3);
    }

    /**
     * Export pending entries (the given ids, or every pending entry matching the filters) as one batch.
     *
     * @param  list<int>  $ids
     * @param  JournalFilters  $filters
     */
    public function export(User $user, array $ids, array $filters): JournalExportBatch
    {
        return DB::transaction(function () use ($user, $ids, $filters): JournalExportBatch {
            $entries = $this->lockPending($ids, $filters);
            $company = Company::current();
            $now = now();
            $total = $entries->reduce(fn (BigDecimal $sum, InventoryJournalEntry $entry): BigDecimal => $sum->plus($entry->amount), BigDecimal::zero());
            $batch = JournalExportBatch::query()->create([
                'company_id' => $company->id,
                'number' => $this->nextBatchNumber($company->id, CarbonImmutable::today()->year),
                'filters' => $ids === [] ? $filters : ['ids' => $ids],
                'entry_count' => $entries->count(),
                'total' => (string) $total->toScale(4),
                'exported_by' => $user->id,
                'exported_at' => $now,
            ]);

            InventoryJournalEntry::query()
                ->whereIn('id', $entries->modelKeys())
                ->where('status', JournalStatus::Pending)
                ->update(['status' => JournalStatus::Exported, 'export_batch_id' => $batch->id, 'exported_at' => $now, 'updated_at' => $now]);

            ActivityLogger::record('accounting.journals.exported', $batch, "Exported {$entries->count()} journal entries as {$batch->number} (".Format::money($total).').');

            return $batch;
        }, attempts: 3);
    }

    /**
     * CSV rows of a batch (header first). Text that a spreadsheet could evaluate is neutralised.
     *
     * @return list<list<string>>
     */
    public function csvRows(JournalExportBatch $batch): array
    {
        $entries = $batch->entries()->orderBy('entry_date')->orderBy('id')->get();
        $labels = $this->sources->labels($entries);
        $rows = [['Batch', 'Entry', 'Date', 'Source', 'Debit account', 'Debit name', 'Credit account', 'Credit name', 'Amount', 'Memo']];

        foreach ($entries as $entry) {
            $rows[] = array_map($this->neutralise(...), [
                $batch->number,
                (string) $entry->id,
                $entry->entry_date->toDateString(),
                $labels[$entry->id]['label'] ?? '',
                $entry->debit_account,
                JournalSources::accountName($entry->debit_account),
                $entry->credit_account,
                JournalSources::accountName($entry->credit_account),
                (string) BigDecimal::of($entry->amount)->toScale(2, RoundingMode::HalfUp),
                (string) $entry->memo,
            ]);
        }

        return $rows;
    }

    /**
     * @param  list<int>  $ids
     * @param  JournalFilters  $filters
     * @return Collection<int, InventoryJournalEntry>
     */
    private function lockPending(array $ids, array $filters): Collection
    {
        $query = $ids === []
            ? $this->query([...$filters, 'status' => JournalStatus::Pending->value])
            : InventoryJournalEntry::query()->where('company_id', Company::current()->id)->whereIn('id', $ids);
        $entries = $query->orderBy('id')->lockForUpdate()->get();

        if ($ids !== [] && ($entries->count() !== count(array_unique($ids)) || $entries->contains(fn (InventoryJournalEntry $entry): bool => $entry->status !== JournalStatus::Pending))) {
            throw new StockRuleException('Some selected entries are already posted or exported. Refresh the list and try again.', 'journals');
        }

        if ($entries->isEmpty()) {
            throw new StockRuleException('There are no pending entries to hand over.', 'journals');
        }

        return $entries;
    }

    private function neutralise(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 && ! is_numeric($value) ? "'".$value : $value;
    }

    private function nextBatchNumber(int $companyId, int $year): string
    {
        $now = now();
        DB::table('document_sequences')->insertOrIgnore([
            'company_id' => $companyId,
            'prefix' => 'JX',
            'year' => $year,
            'next_number' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sequence = fn () => DB::table('document_sequences')->where('company_id', $companyId)->where('prefix', 'JX')->where('year', $year);
        $number = (int) ($sequence()->lockForUpdate()->value('next_number') ?? 1);
        $sequence()->update(['next_number' => $number + 1, 'updated_at' => $now]);

        return sprintf('JX-%d-%04d', $year, $number);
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
