<?php

namespace App\Console\Commands;

use App\Accounting\ChartBootstrapper;
use App\Accounting\Enums\LedgerMode;
use App\Accounting\LegacyReview;
use App\Models\Company;
use Illuminate\Console\Command;

/**
 * Re-runs the code migration (safe any number of times): seeds missing profile accounts, imports codes in use,
 * copies overrides that have no mapping yet and links journal lines to their accounts.
 */
class MigrateAccountCodes extends Command
{
    protected $signature = 'accounting:migrate-codes';

    protected $description = 'Seed the chart of accounts and migrate today\'s account codes into it (idempotent).';

    public function handle(ChartBootstrapper $bootstrapper): int
    {
        foreach (Company::query()->orderBy('id')->get() as $company) {
            $stats = $bootstrapper->migrateCompany($company, LedgerMode::ExternalCsv);
            $this->info("{$company->name}: {$stats['accounts_added']} profile accounts added, {$stats['imported']} codes imported, {$stats['mappings_added']} mappings added, {$stats['lines_linked']} journal account ids filled.");

            foreach (LegacyReview::open($company->id) as $item) {
                $this->warn('Needs review: '.$item['message']);
            }
        }

        return self::SUCCESS;
    }
}
