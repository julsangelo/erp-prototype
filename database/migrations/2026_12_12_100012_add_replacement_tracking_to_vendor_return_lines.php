<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_return_lines', function (Blueprint $table): void {
            // Replacement returns, in the PO line's unit: the qty reopened for receiving when the return shipped,
            // and how much of it posted receipts have replaced since (allocated oldest return first).
            $table->decimal('qty_reopened', 18, 4)->default(0)->after('qty');
            $table->decimal('qty_replaced', 18, 4)->default(0)->after('qty_reopened');
        });
    }

    public function down(): void
    {
        Schema::table('vendor_return_lines', function (Blueprint $table): void {
            $table->dropColumn(['qty_reopened', 'qty_replaced']);
        });
    }
};
