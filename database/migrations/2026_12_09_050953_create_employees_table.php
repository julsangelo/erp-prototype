<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('employee_number', 16);
            $table->string('legal_name');
            $table->string('display_name')->nullable();
            $table->string('work_email')->nullable();
            $table->string('work_phone', 50)->nullable();
            $table->string('status', 20)->default('draft');
            $table->date('hire_date')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('worksite_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('job_position_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('employment_classification_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('payroll_group_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('pay_basis', 20)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'employee_number']);
            $table->unique(['company_id', 'user_id']);
            $table->index(['company_id', 'legal_name', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employees');
    }
};
