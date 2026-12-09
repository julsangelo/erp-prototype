<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Accounting phase 2, posting API: bank accounts (each on its own Cash in bank sub-account), the accounting pair
 * table new modules write (payables, assets, manual and opening journals) and the idempotency keys of its writes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('bank_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('code', 20);
            $table->string('name', 120);
            $table->string('bank_name', 120);
            $table->string('account_number', 40);
            $table->char('currency', 3)->default('PHP');
            $table->foreignId('gl_account_id')->constrained('gl_accounts');
            $table->unsignedInteger('next_check_no')->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['company_id', 'code']);
            $table->index('gl_account_id');
        });

        Schema::table('accounting_settings', function (Blueprint $table): void {
            $table->foreignId('default_bank_account_id')->nullable()->after('books_closed_until')->constrained('bank_accounts')->nullOnDelete();
        });

        Schema::create('accounting_posting_requests', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('idempotency_key', 150);
            $table->string('source_type', 100);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
            $table->unique(['company_id', 'idempotency_key']);
        });

        Schema::create('accounting_journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('source_type', 100);
            $table->unsignedBigInteger('source_id');
            $table->foreignId('posting_request_id')->nullable()->constrained('accounting_posting_requests');
            $table->date('entry_date');
            $table->string('debit_account', 32);
            $table->string('credit_account', 32);
            $table->foreignId('debit_account_id')->nullable()->constrained('gl_accounts');
            $table->foreignId('credit_account_id')->nullable()->constrained('gl_accounts');
            $table->decimal('amount', 18, 4);
            $table->string('memo')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('gl_journal_id')->nullable()->constrained('gl_journals');
            $table->foreignId('export_batch_id')->nullable()->constrained('journal_export_batches');
            $table->timestamp('exported_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['source_type', 'source_id']);
            $table->index(['company_id', 'entry_date']);
            $table->index(['company_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('accounting_journal_entries');
        Schema::dropIfExists('accounting_posting_requests');

        Schema::table('accounting_settings', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('default_bank_account_id');
        });

        Schema::dropIfExists('bank_accounts');
    }
};
