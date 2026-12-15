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
        // Permission grants remain additive to preserve user and role assignments.
    }
};
