<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing P4 drop-ship: the PO carries the "Deliver to customer" details, and each confirmed supplier
 * delivery is recorded in dropship_confirmations (stock_document_id points at the Inventory DS document,
 * without a foreign key so Purchasing does not depend on Inventory's schema).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->boolean('is_dropship')->default(false);
            $table->string('dropship_customer_name', 150)->nullable();
            $table->string('dropship_contact', 150)->nullable();
            $table->string('dropship_phone', 50)->nullable();
            $table->text('dropship_address')->nullable();
            $table->string('dropship_customer_ref', 100)->nullable();
            $table->unsignedBigInteger('dropship_sales_order_id')->nullable();
        });

        Schema::create('dropship_confirmations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('company_id')->constrained();
            $table->foreignId('purchase_order_id')->constrained();
            $table->unsignedBigInteger('stock_document_id')->nullable()->index('dropship_conf_stock_doc_idx');
            $table->date('delivered_on');
            $table->string('received_by_name', 150);
            $table->string('supplier_dr_no', 100);
            $table->string('attachment_path', 255)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dropship_confirmations');

        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropColumn([
                'is_dropship', 'dropship_customer_name', 'dropship_contact', 'dropship_phone',
                'dropship_address', 'dropship_customer_ref', 'dropship_sales_order_id',
            ]);
        });
    }
};
