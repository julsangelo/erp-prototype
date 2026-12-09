<?php

use App\Accounting\ChartBootstrapper;
use App\Accounting\Enums\LedgerMode;
use App\Models\Company;
use Illuminate\Database\Migrations\Migration;

/**
 * Seeds the chart of every existing company from its business profile, imports every account code in use
 * (unknown ones as "Imported <code>", needs review), copies today's overrides into account_role_mappings and
 * backfills the journal account ids. Existing companies stay on CSV export. Idempotent (accounting:migrate-codes).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (Company::query()->orderBy('id')->get() as $company) {
            app(ChartBootstrapper::class)->migrateCompany($company, LedgerMode::ExternalCsv);
        }
    }

    public function down(): void
    {
        // Data only: the tables are dropped by the schema migration.
    }
};
