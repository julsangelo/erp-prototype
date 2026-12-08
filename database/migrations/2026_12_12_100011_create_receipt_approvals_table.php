<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P2 over-receipt approvals: a goods receipt draft that takes a PO line beyond the
 * over-receipt tolerance waits here for an approver before it can be posted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('receipt_approvals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('purchase_order_id')->constrained('purchase_orders');
            $table->foreignId('stock_document_id')->constrained('stock_documents');
            // [{purchase_order_line_id, qty, cumulative, excess_qty, excess_pct}] in the order line's unit.
            $table->json('lines');
            // Value of the excess qty at the PO net price × fx (pesos): picks the approval matrix band.
            $table->decimal('amount', 18, 4)->default(0);
            $table->string('status', 20)->default('for_approval');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status']);
            $table->index('stock_document_id');
            $table->index('purchase_order_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receipt_approvals');
    }
};
