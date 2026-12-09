<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\BankAccounts;
use App\Accounting\BooksLock;
use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Accounting\DefaultChart;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\Enums\ManualJournalKind;
use App\Accounting\Enums\ManualJournalStatus;
use App\Accounting\LedgerReports;
use App\Http\Controllers\Controller;
use App\Inventory\Format;
use App\Models\AccountingSetting;
use App\Models\BankAccount;
use App\Models\GlAccount;
use App\Models\InventorySetting;
use App\Models\ManualJournal;
use App\Models\User;
use App\Purchasing\Enums\PurchasingProfile;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Accounting settings: ledger (built-in or external CSV), fiscal year start, books closed up to, accounts
 * per warehouse, bank accounts, the GL opening balances summary and the "Load default chart / Add missing accounts
 * for <profile>" action.
 *
 * Books closed up to can move forward (closing also moves Stock frozen up to) or back: the mockup's "an
 * administrator can reopen". Reopening never moves the stock freeze back.
 */
class AccountingSettingsController extends Controller
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly ChartBootstrapper $bootstrapper,
        private readonly BooksLock $books,
        private readonly BankAccounts $banks,
        private readonly LedgerReports $reports,
    ) {}

    public function edit(): Response
    {
        Gate::authorize('accounting.settings.manage');
        $companyId = $this->chart->companyId();
        $settings = AccountingSetting::forCompany($companyId);
        $profile = $this->bootstrapper->profile($companyId);
        $codes = GlAccount::query()->where('company_id', $companyId)->pluck('code')->all();
        $missing = count(array_filter(DefaultChart::for($profile), fn (array $row): bool => ! in_array($row['code'], $codes, true)));

        return Inertia::render('accounting/settings', [
            'settings' => $this->payload($settings),
            'ledgerModes' => array_map(fn (LedgerMode $mode): array => ['value' => $mode->value, 'label' => $mode->label()], LedgerMode::cases()),
            'months' => array_map(fn (int $month): array => ['value' => $month, 'label' => CarbonImmutable::create(2026, $month, 1)->format('F')], range(1, 12)),
            'profile' => ['value' => $profile->value, 'label' => $profile->label()],
            'bankAccounts' => BankAccount::query()->with('account:id,code,name')->where('company_id', $companyId)->orderBy('code')->get()
                ->map(fn (BankAccount $bank): array => [
                    'id' => $bank->id,
                    'code' => $bank->code,
                    'name' => $bank->name,
                    'bank_name' => $bank->bank_name,
                    'account_number' => $bank->account_number,
                    'masked_number' => $bank->maskedNumber(),
                    'currency' => $bank->currency,
                    'gl_account_id' => $bank->gl_account_id,
                    'gl_account' => $bank->account->code,
                    'next_check_no' => $bank->next_check_no,
                    'status' => $bank->status->value,
                    'status_label' => $bank->status->label(),
                    'is_default' => $settings->default_bank_account_id === $bank->id,
                ])->values()->all(),
            'bankGlOptions' => array_map(fn (GlAccount $account): array => ['id' => $account->id, 'code' => $account->code, 'name' => $account->name], $this->banks->glOptions()),
            'openingBalances' => $this->openingSummary($companyId),
            'stockFrozenUntil' => InventorySetting::current()->stock_frozen_until?->toDateString(),
            'chart' => [
                'accounts' => count($codes),
                'missing' => $missing,
                'seeded_profile' => PurchasingProfile::tryFrom((string) $settings->chart_profile)?->label(),
                'seeded_at' => $settings->chart_seeded_at?->format('j M Y'),
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        Gate::authorize('accounting.settings.manage');
        $data = $request->validate([
            'ledger_mode' => ['required', Rule::enum(LedgerMode::class)],
            'fiscal_year_start_month' => ['required', 'integer', 'min:1', 'max:12'],
            'per_warehouse_accounts' => ['required', 'boolean'],
            'books_closed_until' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today'],
        ], [
            'books_closed_until.date_format' => 'Enter the books-closed date as YYYY-MM-DD.',
            'books_closed_until.before_or_equal' => 'The books cannot be closed for a future date.',
            'ledger_mode.*' => 'Choose the built-in general ledger or external accounting software.',
            'fiscal_year_start_month.*' => 'Choose the month the fiscal year starts.',
            'per_warehouse_accounts.*' => 'Choose whether each warehouse has its own inventory account.',
        ]);
        $companyId = $this->chart->companyId();

        DB::transaction(function () use ($data, $companyId, $request): void {
            $settings = AccountingSetting::query()->whereKey(AccountingSetting::forCompany($companyId)->id)->lockForUpdate()->firstOrFail();
            $before = $this->payload($settings);
            $settings->fill([
                'ledger_mode' => LedgerMode::from((string) $data['ledger_mode']),
                'fiscal_year_start_month' => (int) $data['fiscal_year_start_month'],
                'per_warehouse_accounts' => (bool) $data['per_warehouse_accounts'],
            ]);
            $settings->updated_by = $request->user()?->id;
            $settings->save();
            $after = $this->payload($settings);

            if ($before !== $after) {
                ActivityLogger::record('accounting.settings.updated', $settings, 'Updated accounting settings.', ['before' => $before, 'after' => $after]);
            }
        }, attempts: 3);

        $closed = isset($data['books_closed_until']) && is_string($data['books_closed_until']) ? CarbonImmutable::parse($data['books_closed_until']) : null;
        $user = $request->user();
        // Only a request that carries the field changes it (an empty value reopens every period).
        $frozenMoved = $request->exists('books_closed_until') && $this->books->closeUntil($closed, $user instanceof User ? $user : null);

        Inertia::flash('message', $frozenMoved && $closed !== null
            ? "Accounting settings saved. Stock frozen up to moved to {$closed->format('d M Y')}."
            : 'Accounting settings saved.');

        return to_route('accounting.settings.edit');
    }

    /** @return array{journal: array{id: int, number: string, status: string, as_of: string, go_live: string, posted_by: string|null, posted_at: string|null}|null, equity: array{code: string, balance: string}} */
    private function openingSummary(int $companyId): array
    {
        $journal = ManualJournal::query()->with('poster:id,name')->where('company_id', $companyId)->where('kind', ManualJournalKind::Opening)
            ->orderByRaw('case when status = ? then 0 else 1 end', [ManualJournalStatus::Posted->value])->latest('id')->first();
        $equity = $this->chart->find('opening_balance')?->account;
        $balance = $equity === null ? BigDecimal::zero() : $this->reports->balance($equity);

        return [
            'journal' => $journal === null ? null : [
                'id' => $journal->id,
                'number' => $journal->number,
                'status' => $journal->status->label(),
                'as_of' => $journal->entry_date->format('j M Y'),
                'go_live' => $journal->entry_date->addDay()->format('j M'),
                'posted_by' => $journal->poster?->name,
                'posted_at' => $journal->posted_at?->format('j M'),
            ],
            'equity' => [
                'code' => $equity === null ? '3900' : $equity->code,
                'balance' => Format::money($balance->abs()).($balance->isZero() ? '' : ($balance->isPositive() ? ' Dr' : ' Cr')),
            ],
        ];
    }

    /** @return array{ledger_mode: string, fiscal_year_start_month: int, per_warehouse_accounts: bool, books_closed_until: string|null} */
    private function payload(AccountingSetting $settings): array
    {
        return [
            'ledger_mode' => $settings->ledger_mode->value,
            'fiscal_year_start_month' => $settings->fiscal_year_start_month,
            'per_warehouse_accounts' => $settings->per_warehouse_accounts,
            'books_closed_until' => $settings->books_closed_until?->toDateString(),
        ];
    }
}
