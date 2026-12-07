<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 40);
            $table->string('name');
            $table->string('count_type')->default('cycle');
            $table->foreignId('warehouse_id')->constrained();
            $table->foreignId('location_id')->nullable()->constrained('locations');
            $table->string('status')->default('draft');
            $table->timestamp('snapshot_at')->nullable();
            $table->string('counters')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('adjustment_document_id')->nullable()->constrained('stock_documents');
            $table->timestamps();
            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
        });

        Schema::create('stock_count_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('item_id')->constrained();
            $table->foreignId('location_id')->constrained('locations');
            $table->foreignId('lot_id')->nullable()->constrained();
            $table->decimal('expected_qty', 18, 4);
            $table->decimal('counted_qty', 18, 4)->nullable();
            $table->decimal('variance_qty', 18, 4)->nullable();
            $table->decimal('unit_cost_snapshot', 18, 6)->default(0);
            $table->foreignId('reason_code_id')->nullable()->constrained();
            $table->foreignId('counted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('counted_at')->nullable();
            $table->timestamps();
        });

        Schema::table('lots', function (Blueprint $table): void {
            $table->json('qc_tests')->nullable()->after('qc_status');
        });

        Schema::create('item_nrv_estimates', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('item_id')->unique()->constrained();
            $table->decimal('nrv_per_unit', 18, 6);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // Write-down journals (Dr 5195 / Cr 1149) have no stock document.
        Schema::table('inventory_journal_entries', function (Blueprint $table): void {
            $table->foreignId('stock_document_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('item_nrv_estimates');

        Schema::table('lots', function (Blueprint $table): void {
            $table->dropColumn('qc_tests');
        });

        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
    }
};
