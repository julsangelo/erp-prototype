<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds the accounting permission keys (chart of accounts, account mapping, accounting settings).
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PermissionSynchronizer)->sync();
    }

    public function down(): void
    {
        // Additive only.
    }
};
