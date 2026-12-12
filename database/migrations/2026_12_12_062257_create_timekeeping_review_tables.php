<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_corrections', function (Blueprint $table): void {
            $table->foreignId('adjustment_period_id')->nullable()->constrained('payroll_periods');
            $table->foreignId('decided_by')->nullable()->constrained('users');
            $table->dateTime('decided_at')->nullable();
            $table->string('decision', 16)->nullable();
            $table->text('decision_reason')->nullable();
        });

        Schema::table('payroll_periods', function (Blueprint $table): void {
            $table->time('night_starts_at')->nullable();
            $table->time('night_ends_at')->nullable();
            $table->foreignId('timekeeping_locked_by')->nullable()->constrained('users');
            $table->json('timekeeping_snapshot')->nullable();
        });

        Schema::create('timekeeping_days', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('payroll_period_id')->constrained();
            $table->foreignId('employee_id')->constrained();
            $table->date('work_date');
            $table->unsignedInteger('revision');
            $table->char('source_revision', 64);
            $table->json('input');
            $table->json('previous_revisions')->nullable();
            $table->json('approved_night_segments')->nullable();
            $table->json('approved_overtime_segments')->nullable();
            $table->foreignId('assigned_user_id')->nullable()->constrained('users');
            $table->foreignId('approved_by')->nullable()->constrained('users');
            $table->dateTime('approved_at')->nullable();
            $table->string('overtime_decision', 16)->nullable();
            $table->text('overtime_reason')->nullable();
            $table->foreignId('overtime_decided_by')->nullable()->constrained('users');
            $table->dateTime('overtime_decided_at')->nullable();
            $table->unique(['payroll_period_id', 'employee_id', 'work_date'], 'timekeeping_day_unique');
            $table->index(['assigned_user_id', 'work_date']);
        });

        Schema::create('timekeeping_locked_punches', function (Blueprint $table): void {
            $table->foreignId('attendance_punch_id')->primary()->constrained('attendance_punches');
            $table->foreignId('payroll_period_id')->constrained();
        });

        app(PermissionSynchronizer::class)->sync(['hr.timekeeping.approve']);
    }

    public function down(): void
    {
        Schema::dropIfExists('timekeeping_locked_punches');
        Schema::dropIfExists('timekeeping_days');
        Schema::table('payroll_periods', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('timekeeping_locked_by');
            $table->dropColumn(['night_starts_at', 'night_ends_at', 'timekeeping_snapshot']);
        });
        Schema::table('attendance_corrections', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('adjustment_period_id');
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['decided_at', 'decision', 'decision_reason']);
        });
    }
};
