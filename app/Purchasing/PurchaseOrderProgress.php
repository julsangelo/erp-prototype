<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Models\InventorySetting;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Purchasing\Enums\PurchaseOrderStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Receipt rules shared by goods receipts, delivery confirmations and service acceptances: which orders
 * may be received against, the over-receipt tolerance and the received status.
 */
class PurchaseOrderProgress
{
    /** Statuses a receipt may be recorded against. */
    public const array RECEIVABLE = [
        PurchaseOrderStatus::Sent,
        PurchaseOrderStatus::PartiallyReceived,
        PurchaseOrderStatus::Received,
    ];

    public function isReceivable(PurchaseOrder $order): bool
    {
        return in_array($order->status, self::RECEIVABLE, true);
    }

    public function assertReceivable(PurchaseOrder $order, string $field = 'document'): void
    {
        if ($this->isReceivable($order)) {
            return;
        }

        throw new DocumentStateException(match ($order->status) {
            PurchaseOrderStatus::Draft, PurchaseOrderStatus::ForApproval, PurchaseOrderStatus::Approved => "Purchase order {$order->number} is {$order->status->label()}; send it to the supplier before receiving against it.",
            default => "Purchase order {$order->number} is {$order->status->label()}; receipts against it are refused.",
        }, $field);
    }

    /**
     * Cumulative received may exceed the ordered qty by at most the inventory over-receipt tolerance.
     * The ratio is the same in any unit, so the check runs in the order line's unit.
     */
    public function assertWithinTolerance(PurchaseOrderLine $line, BigDecimal $received, string $field): void
    {
        $ordered = BigDecimal::of($line->qty_ordered);

        if ($ordered->isZero() || $received->isLessThanOrEqualTo($ordered)) {
            return;
        }

        $tolerance = BigDecimal::of(InventorySetting::current()->over_receipt_tolerance_pct);
        $limit = $ordered->multipliedBy($tolerance->plus(100))->dividedBy(100, 8, RoundingMode::HalfUp);

        if ($received->isLessThanOrEqualTo($limit)) {
            return;
        }

        $over = $received->minus($ordered)->multipliedBy(100)->dividedBy($ordered, 2, RoundingMode::HalfUp);

        throw new DocumentStateException(sprintf(
            'Received qty is %s%% over the purchase order (tolerance %s%%).',
            $over->strippedOfTrailingZeros(),
            $tolerance->strippedOfTrailingZeros(),
        ), $field);
    }

    /**
     * Sent → partially received → received from the lines' received qty (and back when a receipt is
     * reversed). Orders outside the receivable statuses keep their status.
     *
     * @return PurchaseOrderStatus|null the new status when it changed
     */
    public function refreshStatus(PurchaseOrder $order): ?PurchaseOrderStatus
    {
        if (! $this->isReceivable($order)) {
            return null;
        }

        $lines = PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get();
        $all = $lines->isNotEmpty() && $lines->every(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isGreaterThanOrEqualTo($line->qty_ordered));
        $any = $lines->contains(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isPositive());
        $status = $all ? PurchaseOrderStatus::Received : ($any ? PurchaseOrderStatus::PartiallyReceived : PurchaseOrderStatus::Sent);

        if ($status === $order->status) {
            return null;
        }

        $order->status = $status;
        $order->save();

        return $status;
    }
}
