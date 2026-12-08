<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new PermissionSynchronizer)->sync();
    }

    public function down(): void
    {
        // Keep grants that may already be assigned to roles.
    }
};
