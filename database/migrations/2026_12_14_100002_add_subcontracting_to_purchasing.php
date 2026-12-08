<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('suppliers', function (Blueprint $table): void {
            $table->boolean('is_subcontractor')->default(false)->after('is_preferred');
            // The subcontractor location (Inventory) the components sit in; no FK until that table has the type.
            $table->unsignedBigInteger('subcontract_location_id')->nullable()->after('is_subcontractor');
            $table->index('subcontract_location_id', 'suppliers_subcontract_loc_idx');
        });

        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->foreignId('bom_id')->nullable()->after('asset_class')->constrained('boms')->nullOnDelete();
            $table->unsignedBigInteger('production_order_id')->nullable()->after('bom_id');
            $table->decimal('scrap_qty', 18, 4)->default(0)->after('qty_returned_credit');
            $table->index('production_order_id', 'pol_production_order_idx');
        });
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('bom_id');
            $table->dropIndex('pol_production_order_idx');
            $table->dropColumn(['production_order_id', 'scrap_qty']);
        });

        Schema::table('suppliers', function (Blueprint $table): void {
            $table->dropIndex('suppliers_subcontract_loc_idx');
            $table->dropColumn(['is_subcontractor', 'subcontract_location_id']);
        });
    }
};
