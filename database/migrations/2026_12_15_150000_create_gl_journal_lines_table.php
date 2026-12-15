<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_journal_entries', function (Blueprint $table): void {
            $table->foreignId('gl_journal_id')->nullable()->after('status')->constrained('gl_journals');
        });

        Schema::create('gl_journal_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('journal_id')->constrained('gl_journals')->cascadeOnDelete();
            $table->foreignId('account_id')->constrained('gl_accounts');
            $table->date('entry_date');
            $table->decimal('debit', 18, 4)->default(0);
            $table->decimal('credit', 18, 4)->default(0);
            $table->string('memo')->nullable();
            $table->string('source_line_type')->nullable();
            $table->unsignedBigInteger('source_line_id')->nullable();
            $table->timestamps();
            $table->index(['company_id', 'account_id', 'entry_date'], 'gl_lines_account_date_idx');
            $table->index(['source_line_type', 'source_line_id']);
            $table->unique(['journal_id', 'source_line_type', 'source_line_id', 'account_id', 'debit'], 'gl_lines_source_side_unique');
        });

        DB::table('inventory_journal_entries')
            ->whereNotNull('gl_journal_id')
            ->whereNotNull('debit_account_id')
            ->whereNotNull('credit_account_id')
            ->orderBy('id')
            ->chunkById(500, function ($entries): void {
                $now = now();
                $lines = [];

                foreach ($entries as $entry) {
                    $lines[] = [
                        'company_id' => $entry->company_id,
                        'journal_id' => $entry->gl_journal_id,
                        'account_id' => $entry->debit_account_id,
                        'entry_date' => $entry->entry_date,
                        'debit' => $entry->amount,
                        'credit' => 0,
                        'memo' => $entry->memo,
                        'source_line_type' => 'inventory_journal_entry',
                        'source_line_id' => $entry->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                    $lines[] = [
                        'company_id' => $entry->company_id,
                        'journal_id' => $entry->gl_journal_id,
                        'account_id' => $entry->credit_account_id,
                        'entry_date' => $entry->entry_date,
                        'debit' => 0,
                        'credit' => $entry->amount,
                        'memo' => $entry->memo,
                        'source_line_type' => 'inventory_journal_entry',
                        'source_line_id' => $entry->id,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                DB::table('gl_journal_lines')->insert($lines);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('gl_journal_lines');
        Schema::table('purchase_journal_entries', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('gl_journal_id');
        });
    }
};
