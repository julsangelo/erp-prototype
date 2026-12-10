<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attendance_imports', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->string('source_name');
            $table->string('timezone', 64);
            $table->char('fingerprint', 64);
            $table->char('confirmed_fingerprint', 64)->nullable();
            $table->json('reviewed_rows');
            $table->dateTime('created_at');
            $table->dateTime('confirmed_at')->nullable();
            $table->unique(['company_id', 'confirmed_fingerprint'], 'attendance_confirmed_file_unique');
        });

        Schema::create('attendance_punches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('employee_id')->constrained();
            $table->foreignId('attendance_import_id')->constrained();
            $table->unsignedInteger('source_line');
            $table->json('source_values');
            $table->char('fingerprint', 64);
            $table->date('work_date');
            $table->dateTime('clock_in_at');
            $table->dateTime('clock_out_at')->nullable();
            $table->string('exception', 32)->nullable();
            $table->unique(['company_id', 'fingerprint'], 'attendance_canonical_punch_unique');
            $table->unique(['attendance_import_id', 'source_line'], 'attendance_import_line_unique');
            $table->index(['company_id', 'work_date', 'id'], 'attendance_punch_browse_index');
        });

        Schema::create('attendance_corrections', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attendance_punch_id')->constrained();
            $table->foreignId('actor_id')->constrained('users');
            $table->dateTime('clock_in_at');
            $table->dateTime('clock_out_at');
            $table->text('reason');
            $table->dateTime('created_at');
            $table->index(['attendance_punch_id', 'id'], 'attendance_correction_history_index');
        });

        app(PermissionSynchronizer::class)->sync(['hr.timekeeping.view', 'hr.timekeeping.import', 'hr.timekeeping.manage']);
    }

    public function down(): void
    {
        Schema::dropIfExists('attendance_corrections');
        Schema::dropIfExists('attendance_punches');
        Schema::dropIfExists('attendance_imports');
    }
};
