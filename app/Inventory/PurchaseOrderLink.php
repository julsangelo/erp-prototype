<?php

namespace App\Inventory;

use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Facades\Schema;

/**
 * Optional link from a stock document line to a purchase order line.
 *
 * The column `stock_document_lines.purchase_order_line_id` belongs to the Purchasing module (its migration adds
 * it). Inventory writes and copies it only when the column exists; otherwise the key is ignored silently. The
 * schema check runs once per request (scoped binding) instead of once per line.
 */
#[Scoped]
class PurchaseOrderLink
{
    public const COLUMN = 'purchase_order_line_id';

    private ?bool $enabled = null;

    public function enabled(): bool
    {
        return $this->enabled ??= Schema::hasColumn('stock_document_lines', self::COLUMN);
    }

    /** Normalise a link value from line data (int id, numeric string or null). */
    public function value(mixed $value): ?int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT);

        return $id === false || $id <= 0 ? null : $id;
    }
}
