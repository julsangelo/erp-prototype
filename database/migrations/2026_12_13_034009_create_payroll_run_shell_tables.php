<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_groups', function (Blueprint $table): void {
            $table->string('overtime_policy', 32)->nullable();
            $table->string('lateness_policy', 32)->nullable();
            $table->string('holiday_rest_day_policy', 32)->nullable();
            $table->string('negative_net_policy', 32)->nullable();
        });

        Schema::create('payroll_components', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('code', 32);
            $table->string('label');
            $table->string('category', 32);
            $table->string('classification', 24);
            $table->string('calculation_mode', 12);
            $table->unsignedBigInteger('value_units')->nullable();
            $table->string('tax_treatment', 16);
            $table->string('contribution_treatment', 16);
            $table->string('contribution_scheme', 16)->nullable();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->boolean('is_active');
            $table->timestamps();

            $table->unique(['company_id', 'code', 'effective_from'], 'payroll_component_version');
        });

        Schema::create('payroll_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_group_id')->constrained()->restrictOnDelete();
            $table->foreignId('payroll_period_id')->constrained()->restrictOnDelete();
            $table->foreignId('original_run_id')->nullable()->constrained('payroll_runs')->restrictOnDelete();
            $table->date('pay_date');
            $table->string('run_type', 16);
            $table->string('state', 16)->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->string('reason', 500)->nullable();
            // The period owns the immutable cutoff snapshot. Its digest identifies the attached revision.
            $table->string('source_cutoff_revision', 64)->nullable();
            $table->json('frozen_summary')->nullable();
            $table->timestamps();

            // Both supported engines allow multiple NULL values in this unique index.
            $table->unsignedTinyInteger('regular_slot')->virtualAs("case when run_type = 'regular' then 1 else null end");
            $table->unique(['company_id', 'payroll_group_id', 'payroll_period_id', 'regular_slot'], 'payroll_regular_run');
        });

    }

    public function down(): void
    {
        Schema::dropIfExists('payroll_runs');
        Schema::dropIfExists('payroll_components');
        Schema::table('payroll_groups', function (Blueprint $table): void {
            $table->dropColumn(['overtime_policy', 'lateness_policy', 'holiday_rest_day_policy', 'negative_net_policy']);
        });
    }
};
