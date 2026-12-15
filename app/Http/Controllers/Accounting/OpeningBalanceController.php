<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\Enums\LedgerMode;
use App\Accounting\OpeningBalanceService;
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

class OpeningBalanceController extends Controller
{
    public function index(): Response
    {
        Gate::authorize('accounting.journals.post');
        $companyId = Company::current()->id;
        $posted = GlJournal::query()->where('company_id', $companyId)->where('source_type', 'opening_balance')->exists();
        $settings = AccountingSetting::current();

        return Inertia::render('accounting/opening-balances/index', [
            'accounts' => GlAccount::query()->where('company_id', $companyId)->where('is_header', false)->where('status', 'active')->where('code', '!=', '3900')->orderBy('code')->get(['id', 'code', 'name'])->map(fn (GlAccount $account): array => ['value' => $account->id, 'label' => $account->code.' '.$account->name])->all(),
            'posted' => $posted,
            'closedUntil' => $settings->books_closed_until?->toDateString(),
            'today' => CarbonImmutable::today()->toDateString(),
            'enabled' => $settings->ledger_mode === LedgerMode::BuiltIn,
        ]);
    }

    public function store(Request $request, OpeningBalanceService $service): RedirectResponse
    {
        Gate::authorize('accounting.journals.post');
        $data = $request->validate([
            'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'entries' => ['required', 'array', 'min:1', 'max:500'],
            'entries.*.account_id' => ['required', 'integer', 'distinct', 'min:1'],
            'entries.*.debit' => ['required', 'numeric', 'min:0', 'max:99999999999999.9999', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            'entries.*.credit' => ['required', 'numeric', 'min:0', 'max:99999999999999.9999', 'regex:/^\d{1,14}(\.\d{1,4})?$/'],
            'entries.*.memo' => ['nullable', 'string', 'max:180'],
        ]);
        $rows = [];

        foreach ($data['entries'] as $index => $row) {
            $debit = (string) $row['debit'];
            $credit = (string) $row['credit'];

            $debitAmount = BigDecimal::of($debit);
            $creditAmount = BigDecimal::of($credit);

            if ($debitAmount->isPositive() && $creditAmount->isPositive()) {
                throw ValidationException::withMessages(["entries.{$index}.credit" => 'Enter an amount on either debit or credit, not both.']);
            }

            if ($debitAmount->isZero() && $creditAmount->isZero()) {
                continue;
            }

            $rows[] = ['account_id' => (int) $row['account_id'], 'debit' => $debit, 'credit' => $credit, 'memo' => $row['memo'] ?? null];
        }

        if ($rows === []) {
            throw ValidationException::withMessages(['entries' => 'Enter at least one non-zero opening balance.']);
        }

        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $journal = $service->post($user, (string) $data['date'], $rows);

        Inertia::flash('message', "Opening balances posted as journal {$journal->id}.");

        return to_route('accounting.opening-balances.index');
    }
}
