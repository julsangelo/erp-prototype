<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4A: journal entries leave inventory either through "Post to GL" (one balanced gl_journals row per source
 * document, only when config('inventory.gl_driver') is set) or a CSV export batch. Both are final.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gl_journals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('source_type');
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('source_label')->nullable();
            $table->date('entry_date');
            $table->decimal('total', 18, 4);
            $table->unsignedInteger('entry_count');
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('posted_at');
            $table->timestamps();
            $table->index(['source_type', 'source_id']);
        });

        Schema::create('journal_export_batches', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 40);
            $table->json('filters')->nullable();
            $table->unsignedInteger('entry_count');
            $table->decimal('total', 18, 4);
            $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('exported_at');
            $table->timestamps();
            $table->unique(['company_id', 'number']);
        });

        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->foreignId('gl_journal_id')->nullable()->after('status')->constrained('gl_journals');
            $table->foreignId('export_batch_id')->nullable()->after('gl_journal_id')->constrained('journal_export_batches');
            $table->timestamp('exported_at')->nullable()->after('export_batch_id');
            $table->index(['company_id', 'entry_date']);
        });
    }

    public function down(): void
    {
        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'entry_date']);
            $table->dropConstrainedForeignId('export_batch_id');
            $table->dropConstrainedForeignId('gl_journal_id');
            $table->dropColumn('exported_at');
        });

        Schema::dropIfExists('journal_export_batches');
        Schema::dropIfExists('gl_journals');
    }
};
