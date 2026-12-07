<?php

namespace App\Console\Commands;

use App\Auth\PermissionCatalogue;
use App\Auth\PermissionSynchronizer;
use Illuminate\Console\Command;

class SyncPermissions extends Command
{
    /** @var string */
    protected $signature = 'permissions:sync';

    /** @var string */
    protected $description = 'Insert or update the permission catalogue and built-in roles (never removes custom roles)';

    public function handle(PermissionSynchronizer $synchronizer): int
    {
        $synchronizer->sync();

        $this->info(sprintf(
            'Synced %d permissions and %d built-in roles.',
            count(PermissionCatalogue::permissions()),
            count(PermissionCatalogue::roles()),
        ));

        return self::SUCCESS;
    }
}
