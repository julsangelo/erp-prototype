<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->string('treatment', 10);
            $table->string('unit', 20);
            $table->foreignId('employment_classification_id')->nullable()->constrained()->restrictOnDelete();
            $table->unsignedSmallInteger('minimum_service_days')->nullable();
            $table->string('accrual_frequency', 10);
            $table->unsignedInteger('accrual_units')->nullable();
            $table->unsignedTinyInteger('carryover_month')->nullable();
            $table->unsignedInteger('carryover_limit_units')->nullable();
            $table->unsignedSmallInteger('carryover_expiry_days')->nullable();
            $table->date('policy_starts_on')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('leave_balance_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('leave_type_id')->constrained()->restrictOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 20);
            $table->date('effective_on');
            $table->date('expires_on')->nullable();
            $table->integer('quantity_units');
            $table->integer('credit_units')->default(0);
            $table->integer('consumed_units')->default(0);
            $table->integer('reserved_units')->default(0);
            $table->json('allocations');
            $table->text('reason');
            $table->string('transaction_key', 72);
            $table->timestamp('created_at')->nullable();
            $table->unique(['employee_id', 'leave_type_id', 'transaction_key'], 'leave_bank_transaction_unique');
            $table->index(['company_id', 'employee_id', 'leave_type_id', 'effective_on'], 'leave_bank_effective_index');
        });

        app(PermissionSynchronizer::class)->sync(['hr.leave.view', 'hr.leave.manage']);
    }

    public function down(): void
    {
        Schema::dropIfExists('leave_balance_entries');
        Schema::dropIfExists('leave_types');
    }
};
