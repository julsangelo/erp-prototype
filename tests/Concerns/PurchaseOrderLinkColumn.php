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
 * let the test's rows survive. Nothing has been written yet at this point, so a fresh server transaction is opened on the
 * PDO (Laravel's level stays 1); the usual rollback at tear-down then works again. SQLite runs DDL inside the
 * transaction, so the PDO is still in a transaction there and nothing happens.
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

        // Laravel still counts the test transaction (level 1) but the server has none: reopen it on the PDO directly so
        // savepoints and the tear-down rollback work, without touching Laravel's counter (commit() would throw
        // "There is no active transaction" here).
        $pdo = DB::connection()->getPdo();

        if (DB::connection()->transactionLevel() > 0 && ! $pdo->inTransaction()) {
            $pdo->beginTransaction();
        }
    }
}
