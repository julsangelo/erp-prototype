<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who sent the document for approval: they may not approve it (segregation of duties),
 * even when someone else created it.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['purchase_orders', 'purchase_requests'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->foreignId('submitted_by')->nullable()->after('submitted_at')
                    ->constrained('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        foreach (['purchase_orders', 'purchase_requests'] as $table) {
            Schema::table($table, function (Blueprint $table): void {
                $table->dropConstrainedForeignId('submitted_by');
            });
        }
    }
};
