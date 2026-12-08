<?php

namespace Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * stock_document_lines.purchase_order_line_id belongs to the Purchasing module's migration; Inventory tests that need
 * it add it the same way. Call this first in setUp, before any rows are written.
 *
 * On MySQL an ALTER TABLE implicitly commits the open test transaction, which leaves Laravel's transaction level out of
 * step with the server (the next nested DB::transaction rollback fails with "SAVEPOINT trans2 does not exist") and would
 * let the test's rows survive. Nothing has been written yet at this point, so the empty transaction is closed and a fresh
 * one opened; the usual rollback at tear-down then works again. SQLite runs DDL inside the transaction and needs nothing.
 */
trait PurchaseOrderLinkColumn
{
    protected function ensurePurchaseOrderLinkColumn(): void
    {
        if (Schema::hasColumn('stock_document_lines', 'purchase_order_line_id')) {
            return;
        }

        Schema::table('stock_document_lines', function (Blueprint $table): void {
            $table->unsignedBigInteger('purchase_order_line_id')->nullable()->index();
        });

        $connection = DB::connection();

        if ($connection->getDriverName() !== 'sqlite' && $connection->transactionLevel() > 0) {
            $connection->commit();
            $connection->beginTransaction();
        }
    }
}
