<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        (new PermissionSynchronizer)->sync([
            'hr.payroll.runs.view',
            'hr.payroll.runs.manage',
            'hr.payroll.components.manage',
        ]);
    }

    public function down(): void
    {
        // Preserve existing role grants.
    }
};
