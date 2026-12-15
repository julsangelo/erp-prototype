<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Departments 2: an approval step targets a role (as before), the head of the requesting department or a named
 * user, with a fallback role for the last two. Rules carry the target; steps store what it resolved to at submit
 * (assigned_user_id, or approver_role_id = the fallback role when nobody could be assigned).
 *
 * Existing rules and steps become role targets through the column default.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_rules', function (Blueprint $table): void {
            $table->string('approver_type', 20)->default('role');
            $table->foreignId('approver_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('fallback_role_id')->nullable()->constrained('roles')->nullOnDelete();
        });

        // Required only for role targets now; the foreign key (cascade on role delete) stays.
        Schema::table('approval_rules', function (Blueprint $table): void {
            $table->unsignedBigInteger('approver_role_id')->nullable()->change();
        });

        Schema::table('approval_steps', function (Blueprint $table): void {
            $table->string('approver_type', 20)->default('role');
            $table->foreignId('fallback_role_id')->nullable()->constrained('roles')->nullOnDelete();
            // Why the assignee got the step (head, deputy or user), so labels never depend on today's head.
            $table->string('assigned_as', 10)->nullable();
        });

        if (! Schema::hasColumn('approval_steps', 'assigned_user_id')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }

        if (! Schema::hasIndex('approval_steps', 'approval_steps_assigned_user_index')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                $table->index(['company_id', 'document_type', 'assigned_user_id'], 'approval_steps_assigned_user_index');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('approval_steps', 'approval_steps_assigned_user_index')) {
            Schema::table('approval_steps', function (Blueprint $table): void {
                $table->dropIndex('approval_steps_assigned_user_index');
            });
        }

        Schema::table('approval_steps', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('assigned_user_id');
            $table->dropConstrainedForeignId('fallback_role_id');
            $table->dropColumn(['approver_type', 'assigned_as']);
        });

        // Head and named-user rules go back to their fallback role; a rule left without any role cannot exist
        // in the old schema, so it is removed.
        DB::table('approval_rules')
            ->whereNull('approver_role_id')
            ->whereNotNull('fallback_role_id')
            ->update(['approver_role_id' => DB::raw('fallback_role_id')]);
        DB::table('approval_rules')->whereNull('approver_role_id')->delete();

        Schema::table('approval_rules', function (Blueprint $table): void {
            $table->unsignedBigInteger('approver_role_id')->nullable(false)->change();
        });

        Schema::table('approval_rules', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('approver_user_id');
            $table->dropConstrainedForeignId('fallback_role_id');
            $table->dropColumn('approver_type');
        });
    }
};
