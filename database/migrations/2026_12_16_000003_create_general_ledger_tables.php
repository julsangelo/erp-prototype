<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting phase 2, built-in ledger: GL lines under the existing gl_journals headers (now numbered GL-YYYY-NNNN
 * with a period), purchase entries handed over like inventory ones, and manual journals (OBJ- opening balances
 * now, JV- manual journals in phase 3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gl_journals', function (Blueprint $table): void {
            $table->string('number', 30)->nullable()->after('company_id');
            $table->char('period', 7)->nullable()->after('entry_date');
            $table->unique(['company_id', 'number']);
        });

        Schema::create('gl_journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('gl_journal_id')->constrained('gl_journals');
            $table->foreignId('gl_account_id')->constrained('gl_accounts');
            $table->date('entry_date');
            $table->decimal('debit', 18, 4)->default(0);
            $table->decimal('credit', 18, 4)->default(0);
            $table->string('memo')->nullable();
            $table->string('source_entry_type', 20);
            $table->unsignedBigInteger('source_entry_id');
            $table->timestamps();
            $table->index(['company_id', 'gl_account_id', 'entry_date']);
            $table->index(['company_id', 'entry_date']);
            $table->index(['source_entry_type', 'source_entry_id']);
        });

        Schema::table('purchase_journal_entries', function (Blueprint $table): void {
            $table->foreignId('gl_journal_id')->nullable()->after('status')->constrained('gl_journals');
            $table->foreignId('export_batch_id')->nullable()->after('gl_journal_id')->constrained('journal_export_batches');
            $table->timestamp('exported_at')->nullable()->after('export_batch_id');
            $table->index(['company_id', 'status']);
        });

        Schema::create('manual_journals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('kind', 10);
            $table->string('number', 30);
            $table->date('entry_date');
            $table->string('memo')->nullable();
            $table->string('status', 10)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('reversed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reversed_at')->nullable();
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'kind', 'status']);
        });

        Schema::create('manual_journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('manual_journal_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('line_no');
            $table->foreignId('gl_account_id')->constrained('gl_accounts');
            $table->decimal('debit', 18, 4)->default(0);
            $table->decimal('credit', 18, 4)->default(0);
            $table->string('memo')->nullable();
            $table->timestamps();
            $table->index(['manual_journal_id', 'line_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('manual_journal_lines');
        Schema::dropIfExists('manual_journals');

        Schema::table('purchase_journal_entries', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'status']);
            $table->dropConstrainedForeignId('export_batch_id');
            $table->dropConstrainedForeignId('gl_journal_id');
            $table->dropColumn('exported_at');
        });

        Schema::dropIfExists('gl_journal_lines');

        Schema::table('gl_journals', function (Blueprint $table): void {
            $table->dropUnique(['company_id', 'number']);
            $table->dropColumn(['number', 'period']);
        });
    }
};
