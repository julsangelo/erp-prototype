<?php

namespace Tests\Support;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Accounting\Enums\BankAccountStatus;
use App\Accounting\Enums\ManualJournalKind;
use App\Accounting\Enums\ManualJournalStatus;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\ManualJournal;

/** URLs for the accounting.* routes in RoutePermissionMatrixTest (the chart routes take an {account}). */
final class AccountingRouteFixtures
{
    public static function url(string $name): string
    {
        return match ($name) {
            'accounting.accounts.update', 'accounting.accounts.review', 'accounting.accounts.archive' => route($name, self::account()),
            'accounting.bank-accounts.update' => route($name, self::bank()),
            'accounting.ledger.index', 'accounting.ledger.export-xlsx' => route($name, ['account' => self::account()->id]),
            'accounting.opening-balances.update', 'accounting.opening-balances.destroy', 'accounting.opening-balances.post' => route($name, self::journal()),
            default => route($name),
        };
    }

    private static function bank(): BankAccount
    {
        $companyId = (int) Company::current()->id;
        $header = GlAccount::query()->where('company_id', $companyId)->where('code', '1010')->first();
        $gl = GlAccount::query()->firstOrCreate(['company_id' => $companyId, 'code' => '1019'], [
            'name' => 'Matrix bank', 'type' => AccountType::Asset, 'normal_balance' => AccountType::Asset->normalBalance(),
            'parent_id' => $header?->id, 'is_header' => false, 'is_control' => false, 'status' => AccountStatus::Active,
        ]);

        return BankAccount::query()->firstOrCreate(['company_id' => $companyId, 'code' => 'MATRIX'], [
            'name' => 'Matrix', 'bank_name' => 'Matrix bank', 'account_number' => '0000-1111', 'currency' => 'PHP',
            'gl_account_id' => $gl->id, 'status' => BankAccountStatus::Active,
        ]);
    }

    /** A draft opening-balance journal prepared by someone else, so a poster is not its preparer. */
    private static function journal(): ManualJournal
    {
        $companyId = (int) Company::current()->id;

        return ManualJournal::query()->firstOrCreate(['company_id' => $companyId, 'number' => 'OBJ-2026-9999'], [
            'kind' => ManualJournalKind::Opening, 'entry_date' => now()->subDay()->toDateString(), 'status' => ManualJournalStatus::Draft,
        ]);
    }

    private static function account(): GlAccount
    {
        $companyId = (int) Company::current()->id;

        return GlAccount::query()->where('company_id', $companyId)->where('code', '7999')->first()
            ?? GlAccount::query()->create([
                'company_id' => $companyId,
                'code' => '7999',
                'name' => 'Imported 7999',
                'type' => AccountType::Expense,
                'normal_balance' => AccountType::Expense->normalBalance(),
                'is_header' => false,
                'is_control' => false,
                'status' => AccountStatus::NeedsReview,
            ]);
    }
}
