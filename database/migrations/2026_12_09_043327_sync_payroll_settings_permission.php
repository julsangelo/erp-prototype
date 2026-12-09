<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(fn () => app(PermissionSynchronizer::class)->sync(['hr.payroll.settings.manage']));
    }

    public function down(): void
    {
        // Preserve permission IDs and grants through rollback.
    }
};
