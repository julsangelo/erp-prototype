<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4A: receipt revaluations (landed cost, invoice price differences) write journal entries and idempotency
 * records that belong to a non-stock source document (e.g. a landed cost document of the Purchasing module).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->string('source_type')->nullable()->after('production_order_id');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->index(['source_type', 'source_id']);
        });

        Schema::table('posting_requests', function (Blueprint $table): void {
            $table->foreignId('stock_document_id')->nullable()->change();
            $table->foreignId('result_document_id')->nullable()->change();
            $table->string('source_type')->nullable()->after('result_document_id');
            $table->unsignedBigInteger('source_id')->nullable()->after('source_type');
            $table->json('result')->nullable()->after('source_id');
        });
    }

    public function down(): void
    {
        Schema::table('posting_requests', function (Blueprint $table): void {
            $table->dropColumn(['source_type', 'source_id', 'result']);
        });

        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->dropIndex(['source_type', 'source_id']);
            $table->dropColumn(['source_type', 'source_id']);
        });
    }
};
