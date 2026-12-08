<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            // The part of qty_returned that stayed received (debit memo / refund returns). A replacement
            // return also lowers qty_received, so it is not part of this; net received = received − this.
            $table->decimal('qty_returned_credit', 18, 4)->default(0)->after('qty_returned');
        });

        // Returns shipped before this column existed: everything except replacement returns.
        $replaced = DB::table('vendor_return_lines')
            ->join('vendor_returns', 'vendor_returns.id', '=', 'vendor_return_lines.vendor_return_id')
            ->where('vendor_returns.settlement', 'replacement')
            ->whereIn('vendor_returns.status', ['shipped', 'settled'])
            ->groupBy('vendor_return_lines.purchase_order_line_id')
            ->selectRaw('vendor_return_lines.purchase_order_line_id as line_id, sum(vendor_return_lines.qty) as total')
            ->pluck('total', 'line_id');

        foreach (DB::table('purchase_order_lines')->where('qty_returned', '>', 0)->get(['id', 'qty_returned']) as $line) {
            $credit = max(0, (float) $line->qty_returned - (float) ($replaced[$line->id] ?? 0));
            DB::table('purchase_order_lines')->where('id', $line->id)->update(['qty_returned_credit' => $credit]);
        }
    }

    public function down(): void
    {
        Schema::table('purchase_order_lines', function (Blueprint $table): void {
            $table->dropColumn('qty_returned_credit');
        });
    }
};
