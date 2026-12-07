<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Format;
use App\Inventory\Journal\JournalService;
use App\Inventory\Journal\JournalSources;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\JournalExportBatch;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Journal entries from inventory: list (amounts need inventory.costs.view), Post to GL and CSV export
 * (accounting.journals.post; export and re-download also need inventory.costs.view).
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
        $entries = $this->journals->query($criteria)
            ->orderByDesc('entry_date')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page'])
            ->withQueryString();

        if ($entries->currentPage() > $entries->lastPage()) {
            return to_route('accounting.journals.index', [...$filters, 'page' => $entries->lastPage()]);
        }

        $labels = $this->sources->labels($entries->items());
        $counts = $this->journals->query([...$criteria, 'status' => ''])->reorder()->groupBy('status')->selectRaw('status, count(*) as aggregate')->toBase()->pluck('aggregate', 'status');
        $canPost = Gate::allows('accounting.journals.post');

        return Inertia::render('accounting/journals/index', [
            'filters' => $filters,
            'statusCounts' => [
                'all' => (int) $counts->sum(),
                'pending' => (int) ($counts[JournalStatus::Pending->value] ?? 0),
                'posted' => (int) ($counts[JournalStatus::Posted->value] ?? 0),
                'exported' => (int) ($counts[JournalStatus::Exported->value] ?? 0),
            ],
            'entries' => $entries->through(fn (InventoryJournalEntry $entry): array => [
                'id' => $entry->id,
                'date' => $entry->entry_date->toDateString(),
                'source' => $labels[$entry->id] ?? ['label' => '—', 'href' => null],
                'debit' => ['code' => $entry->debit_account, 'name' => JournalSources::accountName($entry->debit_account)],
                'credit' => ['code' => $entry->credit_account, 'name' => JournalSources::accountName($entry->credit_account)],
                'amount' => $costs ? Format::money($entry->amount) : null,
                // Memos can carry costs (standard cost changes), so they follow the amounts.
                'memo' => $costs ? $entry->memo : null,
                'status' => $entry->status->value,
                'status_label' => $entry->status->label(),
            ]),
            'totals' => $costs ? array_map(fn (array $row): array => [
                'code' => $row['code'],
                'name' => JournalSources::accountName($row['code']),
                'debit' => $row['debit']->isZero() ? '' : Format::money($row['debit']),
                'credit' => $row['credit']->isZero() ? '' : Format::money($row['credit']),
            ], $this->journals->totalsByAccount($criteria)) : null,
            'gl' => ['enabled' => JournalService::glEnabled()],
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

    /** @return array{status: string, from: string, to: string, search: string, per_page: int, page: int} */
    private function filters(Request $request): array
    {
        $status = $this->value($request, 'status');
        $page = filter_var($request->input('page'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $perPage = filter_var($request->input('per_page'), FILTER_VALIDATE_INT);

        return [
            'status' => JournalStatus::tryFrom($status) !== null ? $status : '',
            'from' => $this->date($request, 'from'),
            'to' => $this->date($request, 'to'),
            'search' => mb_substr($this->value($request, 'search'), 0, 100),
            'per_page' => in_array($perPage, [20, 50, 100], true) ? $perPage : 20,
            'page' => $page ?: 1,
        ];
    }

    /**
     * @param  array{status: string, from: string, to: string, search: string, per_page: int, page: int}  $filters
     * @return array{status: string, from: string, to: string, search: string}
     */
    private function criteria(array $filters): array
    {
        return ['status' => $filters['status'], 'from' => $filters['from'], 'to' => $filters['to'], 'search' => $filters['search']];
    }

    /**
     * @param  array{status: string, from: string, to: string, search: string, per_page: int, page: int}  $filters
     * @return array<string, string|int>
     */
    private function query(array $filters): array
    {
        return array_filter([
            'status' => $filters['status'],
            'from' => $filters['from'],
            'to' => $filters['to'],
            'search' => $filters['search'],
            'per_page' => $filters['per_page'] === 20 ? '' : $filters['per_page'],
        ], fn (string|int $value): bool => $value !== '');
    }

    /** @return list<int> */
    private function ids(Request $request): array
    {
        $request->validate([
            'ids' => ['nullable', 'array', 'max:1000'],
            'ids.*' => ['integer', 'min:1'],
        ]);
        $ids = $request->input('ids');

        return is_array($ids) ? array_values(array_unique(array_map('intval', $ids))) : [];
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
