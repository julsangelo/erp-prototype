<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_journal_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->morphs('source');
            $table->date('entry_date');
            $table->string('debit_account', 32);
            $table->string('credit_account', 32);
            $table->decimal('amount', 18, 4);
            $table->string('memo')->nullable();
            $table->string('status', 16)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['company_id', 'entry_date']);
        });

        Schema::table('purchasing_settings', function (Blueprint $table): void {
            $table->json('default_accounts')->nullable()->after('ewt_enabled');
        });
    }

    public function down(): void
    {
        Schema::table('purchasing_settings', function (Blueprint $table): void {
            $table->dropColumn('default_accounts');
        });

        Schema::dropIfExists('purchase_journal_entries');
    }
};
