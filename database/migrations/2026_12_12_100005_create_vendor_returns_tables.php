<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P2 returns to vendor: the return header, its lines (each from one goods receipt line)
 * and the foreign key debit_memos.vendor_return_id was waiting for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendor_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->string('number', 30);
            $table->foreignId('supplier_id')->constrained();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders');
            // The posted Inventory RV document, set when the goods are shipped back.
            $table->foreignId('stock_document_id')->nullable()->constrained('stock_documents')->nullOnDelete();
            $table->string('settlement', 20);
            $table->string('status', 20)->default('draft');
            $table->string('reason', 1000);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'number']);
            $table->index(['company_id', 'status']);
            $table->index('purchase_order_id');
        });

        Schema::create('vendor_return_lines', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('vendor_return_id')->constrained('vendor_returns')->cascadeOnDelete();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines');
            // The goods receipt line the qty is returned from.
            $table->foreignId('stock_document_line_id')->constrained('stock_document_lines');
            $table->foreignId('item_id')->constrained('items');
            $table->foreignId('lot_id')->nullable()->constrained('lots')->nullOnDelete();
            $table->foreignId('from_location_id')->constrained('locations');
            $table->decimal('qty', 18, 4);
            $table->foreignId('uom_id')->constrained('uoms');
            $table->decimal('unit_cost', 18, 6);
            $table->foreignId('reason_code_id')->nullable()->constrained('reason_codes')->nullOnDelete();
            $table->timestamps();

            $table->index('stock_document_line_id');
        });

        Schema::table('debit_memos', function (Blueprint $table): void {
            $table->foreign('vendor_return_id')->references('id')->on('vendor_returns')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debit_memos', function (Blueprint $table): void {
            $table->dropForeign(['vendor_return_id']);
        });
        Schema::dropIfExists('vendor_return_lines');
        Schema::dropIfExists('vendor_returns');
    }
};
