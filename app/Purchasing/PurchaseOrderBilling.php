<?php

namespace App\Purchasing;

use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;

/**
 * Moves a purchase order to "billed" and back after supplier invoices are posted or voided.
 *
 * Billed = every line received in full AND invoiced in full (against qty received for 3-way, qty ordered
 * for 2-way). Requiring the full receipt keeps a billed order closed to further receipts. When an order is
 * no longer billed it goes back to the status its receipts give (received / partially received / sent);
 * receiving owns those statuses otherwise. Call inside the caller's transaction.
 */
class PurchaseOrderBilling
{
    private const array ELIGIBLE = [
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
        PurchaseOrderStatus::Billed,
    ];

    public function refresh(PurchaseOrder $order): void
    {
        $order = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

        if (! in_array($order->status, self::ELIGIBLE, true)) {
            return;
        }

        $lines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get();
        $fullyReceived = $lines->every(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isGreaterThanOrEqualTo($line->qty_ordered));
        $anyReceived = $lines->contains(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isPositive());
        $fullyInvoiced = $lines->every(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_invoiced)->isGreaterThanOrEqualTo(
            $order->match_mode === MatchMode::ThreeWay ? $line->qty_received : $line->qty_ordered,
        ));

        $before = $order->status;

        if ($lines->isNotEmpty() && $fullyReceived && $fullyInvoiced) {
            $after = PurchaseOrderStatus::Billed;
        } elseif ($before === PurchaseOrderStatus::Billed) {
            $after = $fullyReceived ? PurchaseOrderStatus::Received : ($anyReceived ? PurchaseOrderStatus::PartiallyReceived : PurchaseOrderStatus::Sent);
        } else {
            return;
        }

        if ($after === $before) {
            return;
        }

        $order->status = $after;
        $order->save();

        ActivityLogger::record(
            $after === PurchaseOrderStatus::Billed ? 'purchase_order.billed' : 'purchase_order.unbilled',
            $order,
            $after === PurchaseOrderStatus::Billed
                ? "Purchase order {$order->number} is fully billed."
                : "Purchase order {$order->number} is no longer fully billed.",
            ['before' => ['status' => $before->value], 'after' => ['status' => $after->value]],
        );
    }
}
