<?php

namespace App\Http\Controllers\Accounting;

use App\Accounting\ChartBootstrapper;
use App\Accounting\ChartResolver;
use App\Accounting\DefaultChart;
use App\Accounting\Enums\LedgerMode;
use App\Http\Controllers\Controller;
use App\Models\AccountingSetting;
use App\Models\GlAccount;
use App\Purchasing\Enums\PurchasingProfile;
use App\Support\ActivityLogger;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Accounting settings: ledger (built-in or external CSV), fiscal year start, accounts per warehouse and
 * the "Load default chart / Add missing accounts for <profile>" action, and the books-closed date.
 */
class AccountingSettingsController extends Controller
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly ChartBootstrapper $bootstrapper,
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
            'books_closed_until' => ['sometimes', function (string $attribute, mixed $value, \Closure $fail): void {
                $closed = AccountingSetting::current()->books_closed_until?->toDateString();

                if (($value === null || $value === '') && $closed !== null) {
                    $fail("The books are already closed through {$closed}; the close date can only move forward.");

                    return;
                }

                if ($value === null || $value === '') {
                    return;
                }

                if (! is_string($value) || ! CarbonImmutable::hasFormat($value, 'Y-m-d') || CarbonImmutable::parse($value)->toDateString() !== $value) {
                    $fail('Choose a valid books-closed date.');

                    return;
                }

                if ($value > CarbonImmutable::today()->toDateString()) {
                    $fail('The books-closed date cannot be in the future.');
                } elseif ($closed !== null && $value < $closed) {
                    $fail("The books are already closed through {$closed}; the close date can only move forward.");
                }
            }],
        ], [
            'ledger_mode.*' => 'Choose the built-in general ledger or external accounting software.',
            'fiscal_year_start_month.*' => 'Choose the month the fiscal year starts.',
            'per_warehouse_accounts.*' => 'Choose whether each warehouse has its own inventory account.',
        ]);
        $companyId = $this->chart->companyId();

        DB::transaction(function () use ($data, $companyId, $request): void {
            $settings = AccountingSetting::query()->whereKey(AccountingSetting::forCompany($companyId)->id)->lockForUpdate()->firstOrFail();
            $closedUntil = $data['books_closed_until'] ?? $settings->books_closed_until?->toDateString();
            $previousClose = $settings->books_closed_until?->toDateString();

            if ($previousClose !== null && (! is_string($closedUntil) || $closedUntil < $previousClose)) {
                throw ValidationException::withMessages(['books_closed_until' => "The books are already closed through {$previousClose}; the close date can only move forward."]);
            }

            if (is_string($closedUntil) && $closedUntil > CarbonImmutable::today()->toDateString()) {
                throw ValidationException::withMessages(['books_closed_until' => 'The books-closed date cannot be in the future.']);
            }
            $before = $this->payload($settings);
            $settings->fill([
                'ledger_mode' => LedgerMode::from((string) $data['ledger_mode']),
                'fiscal_year_start_month' => (int) $data['fiscal_year_start_month'],
                'per_warehouse_accounts' => (bool) $data['per_warehouse_accounts'],
                'books_closed_until' => $closedUntil,
            ]);
            $settings->updated_by = $request->user()?->id;
            $settings->save();
            $after = $this->payload($settings);

            if ($before !== $after) {
                ActivityLogger::record('accounting.settings.updated', $settings, 'Updated accounting settings.', ['before' => $before, 'after' => $after]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Accounting settings saved.');

        return to_route('accounting.settings.edit');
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
