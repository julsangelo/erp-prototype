<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            // Snapshot of the "prices include VAT" setting when the order was priced, so receiving and
            // invoicing read the net price from the order, not from today's setting.
            $table->boolean('prices_include_vat')->default(false)->after('fx_rate');
        });

        // Existing orders were priced under their company's current setting.
        $companies = DB::table('purchasing_settings')->where('prices_include_vat', true)->pluck('company_id');

        if ($companies->isNotEmpty()) {
            DB::table('purchase_orders')->whereIn('company_id', $companies)->update(['prices_include_vat' => true]);
        }
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table): void {
            $table->dropColumn('prices_include_vat');
        });
    }
};
