<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\Enums\LedgerMode;
use App\Accounting\ManualJournalService;
use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\GlJournal;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ManualJournalController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('accounting.ledger.view');
        $companyId = Company::current()->id;
        $settings = AccountingSetting::current();

        return Inertia::render('accounting/manual-journals/index', [
            'accounts' => GlAccount::query()->where('company_id', $companyId)->where('is_header', false)->where('status', 'active')->orderBy('code')->get(['id', 'code', 'name'])->map(fn (GlAccount $account): array => ['value' => (string) $account->id, 'label' => $account->code.' '.$account->name])->all(),
            'today' => CarbonImmutable::today()->toDateString(),
            'closedUntil' => $settings->books_closed_until?->toDateString(),
            'enabled' => $settings->ledger_mode === LedgerMode::BuiltIn,
            'recent' => GlJournal::query()->where('company_id', $companyId)->where('source_type', 'manual_journal')->orderByDesc('entry_date')->orderByDesc('id')->limit(20)->get()
                ->map(fn (GlJournal $journal): array => ['number' => $journal->number, 'date' => $journal->entry_date->toDateString(), 'description' => $journal->source_label, 'total' => $journal->total, 'line_count' => $journal->entry_count])->all(),
        ]);
    }

    public function store(Request $request, ManualJournalService $service): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'description' => ['required', 'string', 'max:180'],
            'entries' => ['required', 'array', 'min:2', 'max:500'],
            'entries.*.account_id' => ['required', 'integer', 'min:1'],
            'entries.*.debit' => ['required', 'numeric', 'min:0', 'max:99999999999999.9999', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            'entries.*.credit' => ['required', 'numeric', 'min:0', 'max:99999999999999.9999', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            'entries.*.memo' => ['nullable', 'string', 'max:180'],
        ]);
        $rows = [];
        foreach ($data['entries'] as $index => $row) {
            $debit = BigDecimal::of((string) $row['debit']);
            $credit = BigDecimal::of((string) $row['credit']);
            if ($debit->isPositive() && $credit->isPositive()) {
                throw ValidationException::withMessages(["entries.{$index}.credit" => 'Enter an amount on either debit or credit, not both.']);
            }
            if ($debit->isZero() && $credit->isZero()) {
                continue;
            }
            $rows[] = ['account_id' => (int) $row['account_id'], 'debit' => (string) $debit, 'credit' => (string) $credit, 'memo' => $row['memo'] ?? null];
        }
        if (count($rows) < 2) {
            throw ValidationException::withMessages(['entries' => 'Add at least two non-zero journal lines.']);
        }
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $journal = $service->post($user, (string) $data['date'], (string) $data['description'], $rows);
        Inertia::flash('message', "Manual journal {$journal->number} posted.");

        return to_route('accounting.manual-journals.index');
    }
}
