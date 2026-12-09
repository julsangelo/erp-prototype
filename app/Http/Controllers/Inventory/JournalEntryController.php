<?php

namespace App\Http\Controllers\Inventory;

use App\Accounting\AccountingSources;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Format;
use App\Inventory\Journal\JournalService;
use App\Inventory\Journal\JournalSources;
use App\Models\AccountingJournalEntry;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\JournalExportBatch;
use App\Models\PurchaseJournalEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use stdClass;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Journal entries from inventory, purchasing and the accounting modules (Source filter), with account names from
 * the chart of accounts: list (amounts need inventory.costs.view), Post to GL and CSV export
 * (accounting.journals.post; export and re-download also need inventory.costs.view). Purchase entries are listed
 * and handed over only for purchasing.prices.view; accounting entries for accounting.ledger.view or
 * accounting.journals.post.
 */
class JournalEntryController extends Controller
{
    use InventoryPages;

    public function __construct(
        private readonly JournalService $journals,
        private readonly JournalSources $sources,
    ) {}

    public function index(Request $request): Response|RedirectResponse
    {
        abort_unless(Gate::any(['inventory.reports.view', 'accounting.journals.post']), 403);

        $filters = $this->filters($request);
        $costs = $this->canSeeCosts();
        $criteria = $this->criteria($filters);
        $entries = $this->journals->listing($criteria)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->orderBy('kind')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page'])
            ->withQueryString();

        if ($entries->currentPage() > $entries->lastPage()) {
            return to_route('accounting.journals.index', [...$filters, 'page' => $entries->lastPage()]);
        }

        $rows = collect($entries->items());
        $idsOf = fn (string $kind): array => $rows->where('kind', $kind)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $labels = $this->journals->labels([
            JournalService::SOURCE_INVENTORY => InventoryJournalEntry::query()->whereKey($idsOf(JournalService::SOURCE_INVENTORY))->get(),
            JournalService::SOURCE_PURCHASING => PurchaseJournalEntry::query()->with('source')->whereKey($idsOf(JournalService::SOURCE_PURCHASING))->get(),
            JournalService::SOURCE_ACCOUNTING => AccountingJournalEntry::query()->whereKey($idsOf(JournalService::SOURCE_ACCOUNTING))->get(),
        ]);
        $sourceTypes = AccountingJournalEntry::query()->whereKey($idsOf(JournalService::SOURCE_ACCOUNTING))->pluck('source_type', 'id')->all();
        $totals = $costs ? $this->journals->totalsByAccount($criteria) : [];
        $names = $this->sources->accountNames([
            ...$rows->pluck('debit_account')->all(),
            ...$rows->pluck('credit_account')->all(),
            ...array_column($totals, 'code'),
        ]);
        $account = fn (string $code): array => ['code' => $code, 'name' => $names[$code] ?? 'Not in chart'];
        $counts = $this->journals->listing([...$criteria, 'status' => ''])->groupBy('status')->selectRaw('status, count(*) as aggregate')->pluck('aggregate', 'status');
        $canPost = Gate::allows('accounting.journals.post');

        return Inertia::render('accounting/journals/index', [
            'filters' => $filters,
            'statusCounts' => [
                'all' => (int) $counts->sum(),
                'pending' => (int) ($counts[JournalStatus::Pending->value] ?? 0),
                'posted' => (int) ($counts[JournalStatus::Posted->value] ?? 0),
                'exported' => (int) ($counts[JournalStatus::Exported->value] ?? 0),
            ],
            'entries' => $entries->through(function (stdClass $row) use ($labels, $account, $costs, $sourceTypes): array {
                $kind = (string) $row->kind;
                $status = JournalStatus::from((string) $row->status);

                return [
                    'id' => (int) $row->id,
                    'key' => "{$kind}-{$row->id}",
                    'kind' => $kind,
                    'kind_label' => match ($kind) {
                        JournalService::SOURCE_PURCHASING => 'Purchasing',
                        JournalService::SOURCE_ACCOUNTING => AccountingSources::group((string) ($sourceTypes[(int) $row->id] ?? '')),
                        default => 'Inventory',
                    },
                    // Every listed entry can be handed over: the list only holds the kinds the user may see.
                    'selectable' => true,
                    'date' => CarbonImmutable::parse((string) $row->entry_date)->toDateString(),
                    'source' => $labels["{$kind}#{$row->id}"] ?? ['label' => '—', 'href' => null],
                    'debit' => $account((string) $row->debit_account),
                    'credit' => $account((string) $row->credit_account),
                    'amount' => $costs ? Format::money((string) $row->amount) : null,
                    // Memos can carry costs (standard cost changes), so they follow the amounts.
                    'memo' => $costs ? $row->memo : null,
                    'status' => $status->value,
                    'status_label' => $status->label(),
                ];
            }),
            'sources' => $this->sourceOptions(),
            'totals' => $costs ? array_map(fn (array $row): array => [
                'code' => $row['code'],
                'name' => $names[$row['code']] ?? 'Not in chart',
                'debit' => $row['debit']->isZero() ? '' : Format::money($row['debit']),
                'credit' => $row['credit']->isZero() ? '' : Format::money($row['credit']),
            ], $totals) : null,
            'gl' => ['enabled' => JournalService::glEnabled()],
            // Post to GL and Export CSV hand over every pending entry the user can see that matches the filters.
            'handOverPending' => $this->journals->pendingCount($criteria),
            'batches' => $canPost && $costs ? JournalExportBatch::query()
                ->with('exporter:id,name')
                ->where('company_id', Company::current()->id)
                ->latest('id')
                ->limit(10)
                ->get()
                ->map(fn (JournalExportBatch $batch): array => [
                    'id' => $batch->id,
                    'number' => $batch->number,
                    'exported_at' => $batch->exported_at->toDateTimeString(),
                    'exported_by' => $this->userName($batch->exporter),
                    'entry_count' => $batch->entry_count,
                    'total' => Format::money($batch->total),
                ])->values()->all() : [],
            'can' => [
                'post' => $canPost,
                'export' => $canPost && $costs,
            ],
            'pageSizes' => [20, 50, 100],
        ]);
    }

    public function post(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');

        $filters = $this->filters($request);
        $journals = $this->journals->postToGl($this->actor($request), $this->ids($request), $this->criteria($filters));
        $count = count($journals);
        Inertia::flash('message', "Posted {$count} ".($count === 1 ? 'journal' : 'journals').' to the general ledger.');

        return to_route('accounting.journals.index', $this->query($filters));
    }

    public function export(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        Gate::authorize('inventory.costs.view');

        $filters = $this->filters($request);
        $batch = $this->journals->export($this->actor($request), $this->ids($request), $this->criteria($filters));
        Inertia::flash('message', "Exported {$batch->entry_count} entries as {$batch->number}. They are now locked.");
        Inertia::flash('download', route('accounting.journals.batches.download', $batch));

        return to_route('accounting.journals.index', $this->query([...$filters, 'status' => JournalStatus::Exported->value]));
    }

    public function download(JournalExportBatch $batch): StreamedResponse
    {
        Gate::authorize('accounting.journals.post');
        Gate::authorize('inventory.costs.view');
        abort_unless($batch->company_id === Company::current()->id, 404);

        $rows = $this->journals->csvRows($batch);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            foreach ($rows as $row) {
                fputcsv($out, $row, escape: '');
            }

            fclose($out);
        }, "journal-entries-{$batch->number}.csv", ['Content-Type' => 'text/csv']);
    }

    /**
     * Pair tables the user may see: purchase entries carry purchase amounts (purchasing.prices.view), accounting
     * entries come from payables, assets and journals (accounting.ledger.view or accounting.journals.post).
     *
     * @return list<string>
     */
    private function kinds(): array
    {
        return array_values(array_filter([
            JournalService::SOURCE_INVENTORY,
            Gate::allows('purchasing.prices.view') ? JournalService::SOURCE_PURCHASING : null,
            Gate::any(['accounting.ledger.view', 'accounting.journals.post']) ? JournalService::SOURCE_ACCOUNTING : null,
        ]));
    }

    /** @return list<array{value: string, label: string}> */
    private function sourceOptions(): array
    {
        $kinds = $this->kinds();
        $options = [['value' => JournalService::SOURCE_INVENTORY, 'label' => 'Inventory']];

        if (in_array(JournalService::SOURCE_PURCHASING, $kinds, true)) {
            $options[] = ['value' => JournalService::SOURCE_PURCHASING, 'label' => 'Purchasing'];
        }

        if (in_array(JournalService::SOURCE_ACCOUNTING, $kinds, true)) {
            foreach (JournalService::accountingSources() as $value => $label) {
                $options[] = ['value' => $value, 'label' => $label];
            }
        }

        return $options;
    }

    /** @return array{status: string, from: string, to: string, search: string, source: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $status = $this->value($request, 'status');
        $source = $this->value($request, 'source');
        $sources = array_column($this->sourceOptions(), 'value');
        $page = filter_var($request->input('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $perPage = filter_var($request->input('per_page'), FILTER_VALIDATE_INT);

        return [
            'status' => JournalStatus::tryFrom($status) !== null ? $status : '',
            'from' => $this->date($request, 'from'),
            'to' => $this->date($request, 'to'),
            'search' => mb_substr($this->value($request, 'search'), 0, 100),
            'source' => in_array($source, $sources, true) ? $source : (count($sources) === 1 ? $sources[0] : ''),
            'per_page' => in_array($perPage, [20, 50, 100], true) ? $perPage : 20,
            'page' => $page ?: 1,
        ];
    }

    /**
     * @param  array{status: string, from: string, to: string, search: string, source: string, per_page: int, page: int}  $filters
     * @return array{status: string, from: string, to: string, search: string, source: string, kinds: list<string>}
     */
    private function criteria(array $filters): array
    {
        return ['status' => $filters['status'], 'from' => $filters['from'], 'to' => $filters['to'], 'search' => $filters['search'], 'source' => $filters['source'], 'kinds' => $this->kinds()];
    }

    /**
     * @param  array{status: string, from: string, to: string, search: string, source: string, per_page: int, page: int}  $filters
     * @return array<string, string|int>
     */
    private function query(array $filters): array
    {
        return array_filter([
            'status' => $filters['status'],
            'from' => $filters['from'],
            'to' => $filters['to'],
            'search' => $filters['search'],
            'source' => $filters['source'],
            'per_page' => $filters['per_page'] === 20 ? '' : $filters['per_page'],
        ], fn (string|int $value): bool => $value !== '');
    }

    /**
     * Selected entries per pair table: `ids` (inventory), `purchasing_ids`, `accounting_ids`.
     *
     * @return array<string, list<int>>
     */
    private function ids(Request $request): array
    {
        $fields = ['ids' => JournalService::SOURCE_INVENTORY, 'purchasing_ids' => JournalService::SOURCE_PURCHASING, 'accounting_ids' => JournalService::SOURCE_ACCOUNTING];
        $rules = [];

        foreach (array_keys($fields) as $field) {
            $rules[$field] = ['nullable', 'array', 'max:1000'];
            $rules["{$field}.*"] = ['integer', 'min:1'];
        }

        $request->validate($rules);
        $ids = [];

        foreach ($fields as $field => $kind) {
            $values = $request->input($field);
            $ids[$kind] = is_array($values) ? array_values(array_unique(array_map('intval', $values))) : [];
        }

        return $ids;
    }

    private function value(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? trim($value) : '';
    }

    private function date(Request $request, string $key): string
    {
        $value = $this->value($request, $key);

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : '';
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
