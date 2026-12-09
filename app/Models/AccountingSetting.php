<?php

namespace App\Models;

use App\Accounting\Enums\LedgerMode;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * One row per company. Companies that existed when the module shipped stay on CSV export (the code migration
 * writes their row); a company first seen later starts on the built-in ledger.
 *
 * @property int $id
 * @property int $company_id
 * @property LedgerMode $ledger_mode
 * @property int $fiscal_year_start_month
 * @property CarbonInterface|null $books_closed_until Nothing posts on or before it (BooksLock).
 * @property int|null $default_bank_account_id
 * @property bool $per_warehouse_accounts
 * @property string|null $chart_profile Profile the chart was last seeded from.
 * @property CarbonInterface|null $chart_seeded_at
 * @property array<int, mixed>|null $legacy_review Open legacy review items (LegacyReview).
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['company_id', 'ledger_mode', 'fiscal_year_start_month', 'books_closed_until', 'default_bank_account_id', 'per_warehouse_accounts', 'chart_profile', 'chart_seeded_at'])]
class AccountingSetting extends Model
{
    public static function current(): self
    {
        return self::forCompany(Company::current()->id);
    }

    public static function forCompany(int $companyId, LedgerMode $mode = LedgerMode::BuiltIn): self
    {
        return self::query()->firstOrCreate(
            ['company_id' => $companyId],
            ['ledger_mode' => $mode, 'fiscal_year_start_month' => 1, 'per_warehouse_accounts' => false],
        );
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'ledger_mode' => LedgerMode::class,
            'fiscal_year_start_month' => 'integer',
            'books_closed_until' => 'date',
            'default_bank_account_id' => 'integer',
            'per_warehouse_accounts' => 'boolean',
            'chart_seeded_at' => 'datetime',
            'legacy_review' => 'array',
            'updated_by' => 'integer',
        ];
    }
}
