<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('employee_id')->constrained();
            $table->foreignId('leave_type_id')->constrained();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status')->default('draft');
            $table->unsignedInteger('revision')->default(1);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->json('half_days');
            $table->json('working_days')->nullable();
            $table->json('payroll_groups_by_date')->nullable();
            $table->unsignedInteger('duration_units')->nullable();
            $table->json('history');
            $table->timestamps();

            $table->index(['company_id', 'employee_id', 'status', 'starts_on']);
        });

        if (Schema::hasColumn('approval_steps', 'assigned_user_id')
            && ! Schema::hasIndex('approval_steps', 'approval_steps_assigned_user_index')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                $table->index(['company_id', 'document_type', 'assigned_user_id'], 'approval_steps_assigned_user_index');
            });
        }

        Schema::table('payroll_periods', function (Blueprint $table): void {
            $table->timestamp('locked_at')->nullable();
        });

        app(PermissionSynchronizer::class)->sync(['hr.leave.request', 'hr.leave.approve']);
    }

    public function down(): void
    {
        Schema::table('payroll_periods', function (Blueprint $table): void {
            $table->dropColumn('locked_at');
        });

        if (Schema::hasIndex('approval_steps', 'approval_steps_assigned_user_index')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                $table->dropIndex('approval_steps_assigned_user_index');
            });
        }

        Schema::dropIfExists('leave_requests');
    }
};
