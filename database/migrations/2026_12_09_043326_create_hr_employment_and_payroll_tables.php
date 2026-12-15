<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employment_classifications', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('payroll_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->char('currency', 3);
            $table->string('timezone');
            $table->string('pay_basis', 20);
            $table->string('frequency', 20);
            $table->string('proration_method', 20)->nullable();
            $table->decimal('scheduled_days', 8, 4)->nullable();
            $table->decimal('scheduled_hours', 8, 4)->nullable();
            $table->string('holiday_treatment', 20)->nullable();
            $table->string('rounding_mode', 20)->nullable();
            $table->unsignedTinyInteger('rounding_scale')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('payroll_periods', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_group_id')->constrained()->restrictOnDelete();
            $table->date('cutoff_start');
            $table->date('cutoff_end');
            $table->date('pay_date');
            $table->timestamps();
            $table->unique(['payroll_group_id', 'cutoff_start']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_periods');
        Schema::dropIfExists('payroll_groups');
        Schema::dropIfExists('employment_classifications');
    }
};
