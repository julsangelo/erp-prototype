<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_shifts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('code', 20);
            $table->string('name');
            $table->string('timezone')->default('Asia/Manila');
            $table->string('starts_at', 5);
            $table->string('ends_at', 5);
            $table->boolean('ends_next_day');
            $table->string('work_date_attribution', 10);
            $table->string('holiday_rest_day', 20);
            $table->json('working_days');
            $table->json('breaks');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'code']);
        });

        Schema::create('employee_schedule_assignments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('employee_id')->constrained()->restrictOnDelete();
            $table->foreignId('work_shift_id')->constrained()->restrictOnDelete();
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->timestamps();
            $table->unique(['employee_id', 'effective_from'], 'schedule_employee_effective_from_unique');
        });

        Schema::create('holiday_calendar_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->foreignId('worksite_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('date');
            $table->string('label');
            $table->string('classification');
            $table->string('source');
            $table->string('reference', 1000)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['company_id', 'date', 'worksite_id'], 'holiday_company_date_worksite_unique');
        });

        app(PermissionSynchronizer::class)->sync(['hr.schedules.view', 'hr.schedules.manage']);
    }

    public function down(): void
    {
        Schema::dropIfExists('holiday_calendar_entries');
        Schema::dropIfExists('employee_schedule_assignments');
        Schema::dropIfExists('work_shifts');
    }
};
