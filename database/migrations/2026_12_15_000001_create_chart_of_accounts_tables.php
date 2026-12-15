<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting phase 1: chart of accounts per company, role-to-account mapping and accounting settings.
 * Journal lines keep their codes and also get the account ids (nullable: a code may not be in the chart).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gl_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 10);
            $table->string('name');
            $table->string('type', 20);
            $table->string('normal_balance', 10);
            $table->foreignId('parent_id')->nullable()->constrained('gl_accounts')->nullOnDelete();
            $table->boolean('is_header')->default(false);
            $table->boolean('is_control')->default(false);
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
            $table->index(['company_id', 'status']);
        });

        // scope_id is 0 for the company default so the unique key also covers it (NULLs never collide).
        Schema::create('account_role_mappings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('role', 40);
            $table->string('scope_type', 20);
            $table->unsignedBigInteger('scope_id')->default(0);
            $table->foreignId('gl_account_id')->constrained('gl_accounts');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'role', 'scope_type', 'scope_id'], 'account_role_mappings_unique');
            $table->index('gl_account_id');
        });

        Schema::create('accounting_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->unique()->constrained();
            $table->string('ledger_mode', 20);
            $table->unsignedTinyInteger('fiscal_year_start_month')->default(1);
            $table->date('books_closed_until')->nullable();
            $table->boolean('per_warehouse_accounts')->default(false);
            $table->string('chart_profile', 20)->nullable();
            $table->timestamp('chart_seeded_at')->nullable();
            // Legacy account values the chart could not take (non-digit codes, conflicting overrides): see LegacyReview.
            $table->json('legacy_review')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        foreach (['inventory_journal_entries', 'purchase_journal_entries'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->foreignId('debit_account_id')->nullable()->after('credit_account')->constrained('gl_accounts');
                $table->foreignId('credit_account_id')->nullable()->after('debit_account_id')->constrained('gl_accounts');
            });
        }
    }

    public function down(): void
    {
        foreach (['inventory_journal_entries', 'purchase_journal_entries'] as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('credit_account_id');
                $table->dropConstrainedForeignId('debit_account_id');
            });
        }

        Schema::dropIfExists('accounting_settings');
        Schema::dropIfExists('account_role_mappings');
        Schema::dropIfExists('gl_accounts');
    }
};
