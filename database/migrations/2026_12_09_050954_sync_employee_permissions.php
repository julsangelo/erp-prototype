<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionSynchronizer::class)->sync(['hr.employees.view', 'hr.employees.manage']);
    }

    public function down(): void
    {
        // Preserve permission IDs and grants through rollback.
    }
};
