<?php

use App\Accounting\ChartBootstrapper;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Maps roles added after the chart was seeded (cash_on_hand → 1000) for every company that has a chart.
 * Idempotent: roles that already have a company account are left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('gl_accounts')->distinct()->orderBy('company_id')->pluck('company_id') as $companyId) {
            app(ChartBootstrapper::class)->mapMissingRoles((int) $companyId);
        }
    }

    public function down(): void
    {
        // Data only.
    }
};
