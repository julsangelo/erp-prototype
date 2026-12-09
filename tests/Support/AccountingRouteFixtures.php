<?php

namespace Tests\Support;

use App\Accounting\Enums\AccountStatus;
use App\Accounting\Enums\AccountType;
use App\Models\Company;
use App\Models\GlAccount;

/** URLs for the accounting.* routes in RoutePermissionMatrixTest (the chart routes take an {account}). */
final class AccountingRouteFixtures
{
    public static function url(string $name): string
    {
        return match ($name) {
            'accounting.accounts.update', 'accounting.accounts.review', 'accounting.accounts.archive' => route($name, self::account()),
            default => route($name),
        };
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
