<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\SetupPages;
use App\Inventory\DocumentService;
use App\Inventory\Enums\OpeningBalanceStatus;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Inventory\OpeningBalanceImporter;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\OpeningBalanceImport;
use App\Models\OpeningBalanceImportRow;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings › Opening balances: Upload CSV/.xlsx → Validate → Review → Post. Posting creates ONE opening-balance
 * document that waits for approval (DocumentService::createOpeningBalance).
 */
class OpeningBalanceController extends Controller
{
    use SetupPages;

    private const int PREVIEW_ROWS = 10;

    private const int ISSUE_ROWS = 500;

    public function __construct(private readonly OpeningBalanceImporter $importer) {}

    public function index(): Response
    {
        Gate::authorize('inventory.settings.manage');
        $companyId = Company::current()->id;

        return Inertia::render('inventory/setup/opening-balances', [
            'imports' => OpeningBalanceImport::query()
                ->with(['warehouse', 'document'])
                ->where('company_id', $companyId)
                ->latest('id')
                ->limit(10)
                ->get()
                ->map(fn (OpeningBalanceImport $import): array => [
                    'id' => $import->id,
                    'file_name' => $import->file_name,
                    'balance_date' => $import->balance_date->toDateString(),
                    'warehouse' => $import->warehouse->code ?? '—',
                    'status' => $import->status->value,
                    'rows' => (int) ($import->stats['rows'] ?? 0),
                    'errors' => (int) ($import->stats['errors'] ?? 0),
                    'document' => $import->document === null ? null : ['id' => $import->document->id, 'number' => $import->document->number],
                ])->values()->all(),
            'warehouses' => $this->warehouses($companyId),
            'counterAccounts' => $this->counterAccounts(),
            'defaults' => ['balance_date' => now()->toDateString(), 'counter_account' => $this->counterAccounts()[0]['value']],
            'columns' => OpeningBalanceImporter::COLUMNS,
        ]);
    }

    public function template(): StreamedResponse
    {
        Gate::authorize('inventory.settings.manage');

        return response()->streamDownload(function (): void {
            $out = fopen('php://output', 'w');

            if ($out !== false) {
                fputcsv($out, OpeningBalanceImporter::COLUMNS, escape: '');
                fclose($out);
            }
        }, 'opening-balance-template.csv', ['Content-Type' => 'text/csv']);
    }

    public function upload(Request $request): RedirectResponse
    {
        $companyId = Company::current()->id;
        $data = $request->validate([
            'file' => ['required', 'file', 'extensions:csv,txt,xlsx', 'mimes:csv,txt,xlsx', 'max:5120'],
            'balance_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')->where('company_id', $companyId)->where('status', RecordStatus::Active->value)],
            'counter_account' => ['required', 'string', 'max:30'],
        ], ['balance_date.before_or_equal' => 'The balance date cannot be in the future.']);
        $file = $request->file('file');

        if (! $file instanceof UploadedFile) {
            $this->fail('file', 'Choose a CSV or .xlsx file.');
        }

        $import = DB::transaction(function () use ($request, $data, $companyId, $file): OpeningBalanceImport {
            $import = new OpeningBalanceImport([
                'company_id' => $companyId,
                'file_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                'balance_date' => $this->text($data['balance_date']),
                'warehouse_id' => (int) $data['warehouse_id'],
                'counter_account' => $this->text($data['counter_account']),
                'status' => OpeningBalanceStatus::Uploaded,
            ]);
            $import->created_by = $this->actorId($request);
            $import->save();

            $this->importer->read($import, $file->getRealPath() ?: $file->getPathname(), strtolower($file->getClientOriginalExtension()) === 'xlsx');
            $this->importer->validate($import);

            ActivityLogger::record('opening_balance.uploaded', $import, "Uploaded opening balance file {$import->file_name}.", [
                'after' => $this->snapshot($import),
            ]);

            return $import;
        });

        Inertia::flash('message', 'File checked: '.((int) ($import->stats['errors'] ?? 0)).' row(s) with errors.');

        return to_route('inventory.opening-balances.show', $import);
    }

    public function show(OpeningBalanceImport $import): Response
    {
        Gate::authorize('inventory.settings.manage');
        $costs = Gate::allows('inventory.costs.view');
        $import->load(['warehouse', 'document']);
        $rows = $import->rows()->with(['item.baseUom', 'location'])->get();
        $issues = [];

        foreach ($rows as $row) {
            foreach ($row->issues ?? [] as $issue) {
                $issues[] = [
                    'row_no' => $row->row_no,
                    'sku' => $row->sku,
                    'column' => $issue['column'],
                    'level' => $issue['level'],
                    'message' => $issue['message'],
                    'value' => $this->rawValue($row, $issue['column']),
                ];
            }
        }

        usort($issues, fn (array $a, array $b): int => [$a['level'] === 'error' ? 0 : 1, $a['row_no']] <=> [$b['level'] === 'error' ? 0 : 1, $b['row_no']]);
        $valid = $rows->filter(fn (OpeningBalanceImportRow $row): bool => $row->item_id !== null && $row->location_id !== null);
        $errors = (int) ($import->stats['errors'] ?? 0);
        $creator = $import->created_by === null ? null : User::query()->find($import->created_by);

        return Inertia::render('inventory/setup/opening-balance-show', [
            'import' => [
                'id' => $import->id,
                'file_name' => $import->file_name,
                'balance_date' => $import->balance_date->toDateString(),
                'warehouse' => $import->warehouse === null ? '—' : "{$import->warehouse->code} · {$import->warehouse->name}",
                'counter_account' => $import->counter_account,
                'status' => $import->status->value,
                'created_by' => $creator->name ?? '—',
                'created_at' => $import->created_at?->toIso8601String(),
                'document' => $import->document === null ? null : [
                    'id' => $import->document->id,
                    'number' => $import->document->number,
                    'status' => $import->document->status->value,
                ],
            ],
            'stats' => [
                'rows' => (int) ($import->stats['rows'] ?? 0),
                'valid' => (int) ($import->stats['valid'] ?? 0),
                'warnings' => (int) ($import->stats['warnings'] ?? 0),
                'errors' => $errors,
                'total_value' => $costs ? Format::money((string) ($import->stats['total_value'] ?? '0')) : null,
            ],
            'issues' => array_slice($issues, 0, self::ISSUE_ROWS),
            'issueCount' => count($issues),
            'preview' => $valid->take(self::PREVIEW_ROWS)->map(fn (OpeningBalanceImportRow $row): array => $this->previewRow($row, $costs))->values()->all(),
            'can' => [
                'post' => $import->status === OpeningBalanceStatus::Validated && $errors === 0 && $valid->isNotEmpty()
                    && Gate::allows('inventory.documents.create'),
            ],
        ]);
    }

    public function errors(OpeningBalanceImport $import): StreamedResponse
    {
        Gate::authorize('inventory.settings.manage');
        $rows = $import->rows()->get();

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fputcsv($out, ['row', 'sku', 'column', 'level', 'issue', 'value'], escape: '');

            foreach ($rows as $row) {
                foreach ($row->issues ?? [] as $issue) {
                    fputcsv($out, array_map($this->safeCell(...), [$row->row_no, $row->sku, $issue['column'], $issue['level'], $issue['message'], $this->rawValue($row, $issue['column'])]), escape: '');
                }
            }

            fclose($out);
        }, "opening-balance-{$import->id}-issues.csv", ['Content-Type' => 'text/csv']);
    }

    public function post(Request $request, OpeningBalanceImport $import, DocumentService $documents): RedirectResponse
    {
        Gate::authorize('inventory.documents.create');
        $user = $request->user();

        if (! $user instanceof User) {
            abort(403);
        }

        if ($import->status === OpeningBalanceStatus::Posted) {
            $this->fail('import', 'This import is already posted.');
        }

        if ($import->status !== OpeningBalanceStatus::Validated || $this->importer->errorCount($import) > 0) {
            $this->fail('import', 'Fix the rows with errors and upload the file again before posting.');
        }

        $document = DB::transaction(function () use ($import, $user, $documents) {
            $before = $this->snapshot($import);
            $document = $documents->createOpeningBalance($import, $user);
            $import->refresh();

            ActivityLogger::record('opening_balance.posted', $import, "Posted opening balance file {$import->file_name} as {$document->number}.", [
                'before' => $before,
                'after' => $this->snapshot($import) + ['document_number' => $document->number],
            ]);

            return $document;
        }, attempts: 3);

        Inertia::flash('message', "{$document->number} created and sent for approval.");

        return to_route('inventory.opening-balances.show', $import);
    }

    /** @return list<array{id: int, label: string}> */
    private function warehouses(int $companyId): array
    {
        return array_values(Warehouse::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('code')->get()
            ->map(fn (Warehouse $warehouse): array => ['id' => $warehouse->id, 'label' => "{$warehouse->code} · {$warehouse->name}"])
            ->all());
    }

    /** @return non-empty-list<array{value: string, label: string}> */
    private function counterAccounts(): array
    {
        $code = InventorySetting::current()->defaultAccounts()['opening_balance'];

        return [['value' => $code, 'label' => "{$code} · Opening Balance Equity"]];
    }

    /** Spreadsheets run cells that start with = + - @ (or a tab/CR) as formulas: keep uploaded text inert. */
    private function safeCell(mixed $value): mixed
    {
        if (! is_string($value) || $value === '') {
            return $value;
        }

        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    private function rawValue(OpeningBalanceImportRow $row, string $column): ?string
    {
        $value = $row->getAttribute($column);

        return is_scalar($value) ? (string) $value : null;
    }

    /** @return array<string, mixed> */
    private function previewRow(OpeningBalanceImportRow $row, bool $costs): array
    {
        $item = $row->item;
        $value = $row->unit_cost !== null && $row->qty !== null ? BigDecimal::of($row->unit_cost)->multipliedBy($row->qty) : null;

        return [
            'row_no' => $row->row_no,
            'sku' => $item->sku ?? $row->sku,
            'item' => $item instanceof Item ? $item->name : '',
            'location' => $row->location->code ?? $row->location_code,
            'lot_no' => $row->lot_no,
            'expiry_date' => $row->expiry_date,
            'qty' => Format::raw($row->qty).' '.($row->uom ?? $item?->baseUom->symbol ?? ''),
            'unit_cost' => $costs && $row->unit_cost !== null ? Format::cost($row->unit_cost) : null,
            'value' => $costs && $value !== null ? Format::money($value) : null,
        ];
    }

    /** @return array<string, mixed> */
    private function snapshot(OpeningBalanceImport $import): array
    {
        return [
            'file_name' => $import->file_name,
            'balance_date' => $import->balance_date->toDateString(),
            'warehouse_id' => $import->warehouse_id,
            'counter_account' => $import->counter_account,
            'status' => $import->status->value,
            'stats' => $import->stats,
            'document_id' => $import->document_id,
        ];
    }
}
