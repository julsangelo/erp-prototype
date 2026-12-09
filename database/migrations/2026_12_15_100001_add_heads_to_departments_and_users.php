<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Departments 1: each department gets a named head and deputy (they approve "Head of requesting department"
 * steps) and a free-text cost centre code until the chart of accounts has cost centres. Users belong to at most
 * one department, which defaults the department of their new purchase requests.
 *
 * Foreign keys keep Laravel's default names (all well under MySQL's 64 characters) so dropConstrainedForeignId()
 * works on MySQL and SQLite alike.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('departments', function (Blueprint $table): void {
            $table->foreignId('head_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('deputy_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cost_centre_code', 30)->nullable();
        });

        Schema::table('users', function (Blueprint $table): void {
            $table->foreignId('department_id')->nullable()->constrained('departments')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('department_id');
        });

        Schema::table('departments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('head_user_id');
            $table->dropConstrainedForeignId('deputy_user_id');
            $table->dropColumn('cost_centre_code');
        });
    }
};
