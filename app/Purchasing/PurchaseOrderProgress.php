<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Models\InventorySetting;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Purchasing\Enums\PurchaseOrderStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Collection;

/**
 * Receipt rules shared by goods receipts, delivery confirmations and service acceptances: which orders
 * may be received against, the over-receipt tolerance and the received status.
 */
class PurchaseOrderProgress
{
    /**
     * Statuses a receipt may be recorded against. Billed is deliberately absent: an order is only billed when
     * every line is fully received and invoiced, so nothing is left to receive until an invoice is voided
     * (which reopens the order) or the receipt is reversed.
     */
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
            PurchaseOrderStatus::Billed => "Purchase order {$order->number} is fully received and billed; void the supplier invoice to reopen it before receiving more.",
            default => "Purchase order {$order->number} is {$order->status->label()}; receipts against it are refused.",
        }, $field);
    }

    /**
     * Cumulative received may exceed the ordered qty by at most the inventory over-receipt tolerance.
     * The ratio is the same in any unit, so the check runs in the order line's unit.
     */
    public function assertWithinTolerance(PurchaseOrderLine $line, BigDecimal $received, string $field): void
    {
        $breach = $this->toleranceBreach($line, $received);

        if ($breach !== null) {
            throw new DocumentStateException($breach, $field);
        }
    }

    /** Message when the cumulative received qty is beyond the over-receipt tolerance, null when it is within. */
    public function toleranceBreach(PurchaseOrderLine $line, BigDecimal $received): ?string
    {
        $ordered = BigDecimal::of($line->qty_ordered);

        if ($ordered->isZero() || $received->isLessThanOrEqualTo($ordered)) {
            return null;
        }

        $tolerance = BigDecimal::of(InventorySetting::current()->over_receipt_tolerance_pct);
        $limit = $ordered->multipliedBy($tolerance->plus(100))->dividedBy(100, 8, RoundingMode::HalfUp);

        if ($received->isLessThanOrEqualTo($limit)) {
            return null;
        }

        return sprintf(
            'Received qty is %s%% over the purchase order (tolerance %s%%).',
            $this->overPct($line, $received),
            $tolerance->strippedOfTrailingZeros(),
        );
    }

    /** How far above the ordered qty a cumulative received qty is, in % (2 dp, trailing zeros stripped). */
    public function overPct(PurchaseOrderLine $line, BigDecimal $received): string
    {
        $ordered = BigDecimal::of($line->qty_ordered);

        if ($ordered->isZero()) {
            return '0';
        }

        return (string) $received->minus($ordered)->multipliedBy(100)->dividedBy($ordered, 2, RoundingMode::HalfUp)->strippedOfTrailingZeros();
    }

    /**
     * The status the lines' received qty give an order that is open for receiving: sent → partially
     * received → received. The one place that derives it; PurchaseOrderBilling reuses it when an order
     * leaves billed.
     *
     * @param  Collection<int, PurchaseOrderLine>  $lines
     */
    public function receivedStatus(Collection $lines): PurchaseOrderStatus
    {
        $all = $lines->isNotEmpty() && $lines->every(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isGreaterThanOrEqualTo($line->qty_ordered));
        $any = $lines->contains(fn (PurchaseOrderLine $line): bool => BigDecimal::of($line->qty_received)->isPositive());

        return $all ? PurchaseOrderStatus::Received : ($any ? PurchaseOrderStatus::PartiallyReceived : PurchaseOrderStatus::Sent);
    }

    /**
     * Sent → partially received → received → billed from the lines' received and invoiced qty, and back when
     * a receipt is reversed or an invoice voided. Receiving sets the received statuses; PurchaseOrderBilling
     * is then asked to settle billed, so every receipt path (goods receipts and their reversals, delivery
     * confirmations, service acceptances, amendments) leaves a consistent status. Orders outside
     * these statuses keep theirs.
     *
     * @return PurchaseOrderStatus|null the new status when it changed
     */
    public function refreshStatus(PurchaseOrder $order): ?PurchaseOrderStatus
    {
        $before = $order->status;

        if ($this->isReceivable($order)) {
            $status = $this->receivedStatus(PurchaseOrderLine::query()->where('purchase_order_id', $order->id)->get());

            if ($status !== $order->status) {
                $order->status = $status;
                $order->save();
            }
        } elseif ($order->status !== PurchaseOrderStatus::Billed) {
            return null;
        }

        app(PurchaseOrderBilling::class)->refresh($order);
        $order->refresh();

        return $order->status === $before ? null : $order->status;
    }
}
