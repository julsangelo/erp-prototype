<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_document_lines', function (Blueprint $table): void {
            // Plain indexed column, no FK constraint: Inventory owns this table and copies the link
            // onto reversal lines; Purchasing validates the link when it creates receipts and returns.
            $table->unsignedBigInteger('purchase_order_line_id')->nullable()->after('document_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('stock_document_lines', function (Blueprint $table): void {
            $table->dropIndex(['purchase_order_line_id']);
            $table->dropColumn('purchase_order_line_id');
        });
    }
};
