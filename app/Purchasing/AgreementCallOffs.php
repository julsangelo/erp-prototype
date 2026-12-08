<?php

namespace App\Purchasing;

use App\Inventory\Exceptions\DocumentStateException;
use App\Models\BlanketAgreementLine;
use App\Models\Company;
use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Purchasing\Enums\BlanketAgreementStatus;
use App\Purchasing\Enums\LineType;
use App\Purchasing\Enums\PurchaseOrderStatus;
use App\Purchasing\Enums\PurchasingFeature;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Carbon;

/**
 * @phpstan-import-type LineSnapshot from PurchaseOrderService
 *
 * Call-offs: purchase order lines that draw on a blanket agreement line. Validates them on save,
 * forces the agreement price, and keeps the agreement line's qty_called_off in step with the order
 * (up when it is approved, by the delta when an amendment is approved, down when it is cancelled or closed).
 *
 * Only the undelivered part (qty_ordered - qty_received, in the agreement line's unit: call-offs must use the
 * agreement line's unit) goes back when an order is cancelled or closed; what was received stays called off.
 * Approval (and a qty increase by amendment) needs the agreement to be active on the approval date, inside its
 * valid_from..valid_to window.
 *
 * Price basis: the agreement price is the unit price of the PO line and so has the same VAT basis as the
 * order (the prices_include_vat snapshot on the PO), exactly like supplier price lists.
 */
class AgreementCallOffs
{
    public function enabled(): bool
    {
        return PurchasingSetting::current()->enabled(PurchasingFeature::BlanketAgreements);
    }

    /**
     * Check the call-off lines of a payload and force their unit price to the agreement price.
     *
     * @param  list<LineSnapshot>  $lines
     * @param  array<string, string>  $errors
     * @return list<LineSnapshot>
     */
    public function check(array $lines, Supplier $supplier, string $currency, string $orderDate, ?PurchaseOrder $order, bool $amending, array &$errors): array
    {
        $live = $order !== null && $order->exists ? $order->lines()->get()->keyBy('id') : collect();
        $enabled = $this->enabled();
        $date = Carbon::parse($orderDate);
        $sums = [];
        $first = [];
        $resolved = [];

        foreach ($lines as $position => $line) {
            $id = $line['agreement_line_id'] ?? null;

            if (! is_int($id)) {
                $lines[$position]['agreement_line_id'] = null;

                continue;
            }

            $key = "lines.{$position}.agreement_line_id";
            $existing = is_int($line['id'] ?? null) ? $live->get($line['id']) : null;
            $unchanged = $amending && $existing !== null && $existing->agreement_line_id === $id;

            if (! $enabled && ! $unchanged) {
                $errors[$key] = 'Blanket agreements are switched off in Purchasing settings.';

                continue;
            }

            $agreementLine = $resolved[$id] ??= BlanketAgreementLine::query()
                ->with('agreement')
                ->whereKey($id)
                ->whereHas('agreement', fn ($query) => $query->where('company_id', Company::current()->id))
                ->first();

            if ($agreementLine === null || $agreementLine->agreement === null) {
                $errors[$key] = 'This blanket agreement line does not exist.';

                continue;
            }

            $agreement = $agreementLine->agreement;

            if ($line['line_type'] !== LineType::Stock->value
                || $agreement->supplier_id !== $supplier->id
                || $agreementLine->item_id !== $line['item_id']
                || $agreementLine->uom_id !== $line['uom_id']) {
                $errors[$key] = "Call-offs must be stock lines for the supplier, item and unit of {$agreement->number}.";

                continue;
            }

            if ($agreement->currency !== $currency) {
                $errors[$key] = "{$agreement->number} is in {$agreement->currency}; the order must use the same currency.";

                continue;
            }

            if (! $unchanged && ! $agreement->isUsableOn($date)) {
                $errors[$key] = "{$agreement->number} is not active on {$date->toDateString()}.";

                continue;
            }

            $lines[$position]['unit_price'] = (string) BigDecimal::of($agreementLine->unit_price)->toScale(6, RoundingMode::HalfUp);
            $qty = BigDecimal::of((string) $line['qty_ordered']);

            if ($agreementLine->min_call_off_qty !== null && $qty->isLessThan($agreementLine->min_call_off_qty)) {
                $errors["lines.{$position}.qty"] = "The minimum call-off on {$agreement->number} is ".Decimal::trim($agreementLine->min_call_off_qty).'.';
            }

            $sums[$id] = ($sums[$id] ?? BigDecimal::zero())->plus($qty);
            $first[$id] ??= $position;
        }

        foreach ($sums as $id => $sum) {
            $agreementLine = $resolved[$id];
            $others = BigDecimal::of($agreementLine->qty_called_off)->minus($this->counted($order, $id));

            if ($others->plus($sum)->isGreaterThan($agreementLine->cap())) {
                $errors["lines.{$first[$id]}.qty"] = sprintf(
                    'This call-off goes over %s: %s may still be called off (agreed %s, over-run %s%%).',
                    $agreementLine->agreement?->number,
                    Decimal::trim((string) $agreementLine->cap()->minus($others)->toScale(4, RoundingMode::HalfUp)),
                    Decimal::trim($agreementLine->qty_agreed),
                    Decimal::trim($agreementLine->overrun_pct),
                );
            }
        }

        return $lines;
    }

    /** The first approval of an order books its call-offs. */
    public function onApproved(PurchaseOrder $order): void
    {
        $this->adjust($this->sums($order), [], $order->number);
    }

    /**
     * An approved amendment books only the change: $after are the amended lines.
     *
     * @param  list<array<string, mixed>>  $after  line snapshots
     */
    public function onAmended(PurchaseOrder $order, array $after): void
    {
        $this->adjust($this->snapshotSums($after), $this->sums($order), $order->number);
    }

    /** A cancelled order gives its undelivered call-offs back (only once they were booked). */
    public function onCancelled(PurchaseOrder $order): void
    {
        if ($this->isCounted($order)) {
            $this->adjust([], $this->sums($order, true), $order->number);
        }
    }

    /** A closed order gives back the part that was never delivered (call this before the status changes). */
    public function onClosed(PurchaseOrder $order): void
    {
        if ($this->isCounted($order)) {
            $this->adjust([], $this->sums($order, true), $order->number);
        }
    }

    /** Qty of the order's lines on an agreement line that is already in qty_called_off. */
    private function counted(?PurchaseOrder $order, int $agreementLineId): BigDecimal
    {
        if ($order === null || ! $this->isCounted($order)) {
            return BigDecimal::zero();
        }

        return $this->sums($order)[$agreementLineId] ?? BigDecimal::zero();
    }

    private function isCounted(PurchaseOrder $order): bool
    {
        return $order->exists && $order->approved_at !== null && $order->status !== PurchaseOrderStatus::Cancelled;
    }

    /**
     * @param  bool  $undelivered  only qty_ordered - qty_received per line (never below zero)
     * @return array<int, BigDecimal>
     */
    private function sums(PurchaseOrder $order, bool $undelivered = false): array
    {
        $sums = [];

        foreach ($order->lines()->whereNotNull('agreement_line_id')->get() as $line) {
            $id = (int) $line->agreement_line_id;
            $qty = BigDecimal::of($line->qty_ordered);

            if ($undelivered) {
                $qty = $qty->minus($line->qty_received);
                $qty = $qty->isNegative() ? BigDecimal::zero() : $qty;
            }

            $sums[$id] = ($sums[$id] ?? BigDecimal::zero())->plus($qty);
        }

        return $sums;
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<int, BigDecimal>
     */
    private function snapshotSums(array $lines): array
    {
        $sums = [];

        foreach ($lines as $line) {
            $id = $line['agreement_line_id'] ?? null;

            if (is_int($id)) {
                $sums[$id] = ($sums[$id] ?? BigDecimal::zero())->plus((string) $line['qty_ordered']);
            }
        }

        return $sums;
    }

    /**
     * Move qty_called_off by (add − remove) per agreement line, re-checking the cap and that the agreement is
     * still active wherever the qty goes up.
     *
     * @param  array<int, BigDecimal>  $add
     * @param  array<int, BigDecimal>  $remove
     */
    private function adjust(array $add, array $remove, string $document): void
    {
        $ids = array_unique([...array_keys($add), ...array_keys($remove)]);
        sort($ids);

        foreach ($ids as $id) {
            $line = BlanketAgreementLine::query()->with('agreement')->whereKey($id)->lockForUpdate()->first();

            if ($line === null) {
                continue;
            }

            $delta = ($add[$id] ?? BigDecimal::zero())->minus($remove[$id] ?? BigDecimal::zero());

            if ($delta->isZero()) {
                continue;
            }

            $next = BigDecimal::of($line->qty_called_off)->plus($delta);

            if ($delta->isPositive()) {
                $number = $line->agreement?->number;

                if ($line->agreement?->status !== BlanketAgreementStatus::Active) {
                    throw new DocumentStateException("{$document} calls off {$number}, which is no longer active.");
                }

                $today = Carbon::today();

                if (! $line->agreement->isUsableOn($today)) {
                    throw new DocumentStateException("{$document} calls off {$number}, which is not valid on {$today->toDateString()} (it runs {$line->agreement->valid_from->toDateString()} to {$line->agreement->valid_to->toDateString()}).");
                }

                if ($next->isGreaterThan($line->cap())) {
                    throw new DocumentStateException("{$document} would take {$number} over its agreed quantity plus over-run.");
                }
            }

            $line->qty_called_off = (string) ($next->isNegative() ? BigDecimal::zero() : $next)->toScale(4, RoundingMode::HalfUp);
            $line->save();
        }
    }
}
