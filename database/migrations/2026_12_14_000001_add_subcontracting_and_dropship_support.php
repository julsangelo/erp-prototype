<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchasing hooks: subcontractor locations (stock we own held at a supplier) and subcontract production orders.
 * Drop-ship documents need no schema change (doc_type is a string).
 *
 * `locations.supplier_id` and `production_orders.purchase_order_line_id` point into the Purchasing module's tables
 * and deliberately have no foreign key (Inventory must migrate without Purchasing).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('locations', function (Blueprint $table): void {
            $table->unsignedBigInteger('supplier_id')->nullable()->after('warehouse_id');
            // One subcontractor location per supplier and company (SubcontractorLocations::forSupplier is idempotent).
            $table->unique(['company_id', 'supplier_id']);
            $table->index('supplier_id');
        });

        Schema::table('production_orders', function (Blueprint $table): void {
            $table->string('order_type', 20)->default('in_house')->after('number');
            $table->unsignedBigInteger('purchase_order_line_id')->nullable()->after('order_type');
            $table->foreignId('consume_location_id')->nullable()->after('wip_location_id')->constrained('locations');
            // Subcontract fees charged to the order (receipts and later price differences while open).
            $table->decimal('external_cost', 18, 4)->default(0)->after('overhead_cost');
            $table->index('purchase_order_line_id');
            $table->index(['company_id', 'order_type']);
        });
    }

    public function down(): void
    {
        Schema::table('production_orders', function (Blueprint $table): void {
            $table->dropIndex(['company_id', 'order_type']);
            $table->dropIndex(['purchase_order_line_id']);
            $table->dropConstrainedForeignId('consume_location_id');
            $table->dropColumn(['order_type', 'purchase_order_line_id', 'external_cost']);
        });

        Schema::table('locations', function (Blueprint $table): void {
            $table->dropIndex(['supplier_id']);
            $table->dropUnique(['company_id', 'supplier_id']);
            $table->dropColumn('supplier_id');
        });
    }
};
