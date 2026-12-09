<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

/**
 * Adds accounting.journals.create (prepare GL opening balances and manual journals).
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
