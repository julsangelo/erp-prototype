<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(PermissionSynchronizer::class)->sync([
            'hr.employees.private.view',
            'hr.employees.private.manage',
            'hr.payroll.employee_details.view',
            'hr.payroll.employee_details.manage',
        ]);
    }

    public function down(): void
    {
        // Preserve permission IDs and grants through rollback.
    }
};
