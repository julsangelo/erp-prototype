<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P2 receiving: delivery confirmations of non-stock and asset lines, service acceptances,
 * and closing a purchase order.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines');
            $table->decimal('qty', 18, 4);
            $table->date('received_at');
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'purchase_order_line_id']);
        });

        Schema::create('service_acceptances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('purchase_order_line_id')->constrained('purchase_order_lines');
            $table->decimal('pct_accepted', 7, 4);
            $table->decimal('cumulative_pct', 7, 4);
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('accepted_at');
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->index(['company_id', 'purchase_order_line_id']);
        });

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->timestamp('closed_at')->nullable()->after('cancelled_by');
            $table->foreignId('closed_by')->nullable()->after('closed_at')->constrained('users')->nullOnDelete();
            $table->string('close_reason', 500)->nullable()->after('closed_by');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('closed_by');
            $table->dropColumn(['closed_at', 'close_reason']);
        });

        Schema::dropIfExists('service_acceptances');
        Schema::dropIfExists('purchase_receipts');
    }
};
