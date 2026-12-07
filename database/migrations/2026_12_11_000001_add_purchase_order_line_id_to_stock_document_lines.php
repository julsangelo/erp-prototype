<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_document_lines', function (Blueprint $table): void {
            $table->foreignId('purchase_order_line_id')->nullable()->after('document_id')
                ->constrained('purchase_order_lines')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_document_lines', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('purchase_order_line_id');
        });
    }
};
