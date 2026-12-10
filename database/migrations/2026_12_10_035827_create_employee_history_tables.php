<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employment_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('effective_from');
            $table->foreignId('worksite_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('job_position_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('employment_classification_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payroll_group_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('manager_id')->nullable()->constrained('employees')->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['employee_id', 'effective_from']);
        });

        Schema::create('employee_compensations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->date('effective_from');
            $table->string('pay_basis', 20);
            $table->unsignedBigInteger('basic_rate_units');
            $table->char('currency', 3)->default('PHP');
            $table->string('change_reason', 500);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['employee_id', 'effective_from']);
        });

        app(PermissionSynchronizer::class)->sync([
            'hr.employees.team.view',
            'hr.payroll.compensation.view',
            'hr.payroll.compensation.manage',
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_compensations');
        Schema::dropIfExists('employment_assignments');
    }
};
