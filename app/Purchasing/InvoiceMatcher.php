<?php

namespace App\Purchasing;

use App\Purchasing\Enums\MatchMode;
use App\Purchasing\Enums\MatchStatus;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Two- and three-way matching of supplier invoice lines against their PO lines. Pure: no database.
 *
 * Qty: the cumulative invoiced qty (other invoices that are not voided + this line) may not exceed the
 * basis × (1 + qty tolerance %), where the basis is qty received (3-way) or qty ordered (2-way). In 3-way
 * nothing received (or no service acceptance) is "no receipt".
 * Price: |invoice price − PO price| ÷ PO price ≤ price tolerance %, OR |difference| × qty ≤ the
 * tolerance amount. A line failing several checks reports the most serious: no receipt > qty > price.
 *
 * @phpstan-type MatchInput array{mode: MatchMode, qty: string, unit_price: string, po_price: string, qty_ordered: string, qty_received: string, qty_invoiced_other: string, qty_pct: string, price_pct: string, price_amount: string}
 * @phpstan-type LineResult array{status: MatchStatus, qty_ok: bool, price_ok: bool, basis: string, qty_limit: string, qty_cumulative: string, qty_allowed: string, qty_over: string, price_diff: string, price_diff_pct: string|null, over_amount: string}
 */
final readonly class InvoiceMatcher
{
    private const int SCALE = 4;

    /**
     * @param  MatchInput  $line
     * @return LineResult
     */
    public function line(array $line): array
    {
        $qty = BigDecimal::of($line['qty']);
        $price = BigDecimal::of($line['unit_price']);
        $poPrice = BigDecimal::of($line['po_price']);
        $basis = BigDecimal::of($line['mode'] === MatchMode::ThreeWay ? $line['qty_received'] : $line['qty_ordered']);
        $other = BigDecimal::of($line['qty_invoiced_other']);
        $cumulative = $other->plus($qty);

        $limit = $basis->multipliedBy(BigDecimal::of($line['qty_pct'])->plus(100))->dividedBy(100, self::SCALE, RoundingMode::HalfUp);
        $allowed = $this->clamp($basis->minus($other), $qty);
        $over = $qty->minus($allowed);

        $diff = $price->minus($poPrice);
        $pct = $poPrice->isZero() ? null : $diff->abs()->multipliedBy(100)->dividedBy($poPrice, self::SCALE, RoundingMode::HalfUp);
        $priceOk = ($pct !== null && $pct->isLessThanOrEqualTo($line['price_pct']))
            || $diff->abs()->multipliedBy($qty)->isLessThanOrEqualTo($line['price_amount']);

        $qtyOk = $cumulative->isLessThanOrEqualTo($limit);

        if ($line['mode'] === MatchMode::ThreeWay && ! BigDecimal::of($line['qty_received'])->isPositive() && $qty->isPositive()) {
            $status = MatchStatus::NoReceipt;
            $overAmount = $qty->multipliedBy($price);
        } elseif (! $qtyOk) {
            $status = MatchStatus::Qty;
            $overAmount = $over->multipliedBy($price);
        } elseif (! $priceOk) {
            $status = MatchStatus::Price;
            $overAmount = $diff->multipliedBy($qty);
        } else {
            $status = MatchStatus::Ok;
            $overAmount = BigDecimal::zero();
        }

        return [
            'status' => $status,
            'qty_ok' => $qtyOk,
            'price_ok' => $priceOk,
            'basis' => (string) $basis->toScale(self::SCALE),
            'qty_limit' => (string) $limit,
            'qty_cumulative' => (string) $cumulative->toScale(self::SCALE),
            'qty_allowed' => (string) $allowed->toScale(self::SCALE),
            'qty_over' => (string) $over->toScale(self::SCALE),
            'price_diff' => (string) $diff->toScale(6),
            'price_diff_pct' => $pct === null ? null : (string) ($diff->isNegative() ? $pct->negated() : $pct),
            'over_amount' => (string) $overAmount->toScale(self::SCALE, RoundingMode::HalfUp),
        ];
    }

    /**
     * @param  list<MatchInput>  $lines
     * @return array{matched: bool, exception_type: MatchStatus|null, lines: list<LineResult>}
     */
    public function match(array $lines): array
    {
        $results = array_map($this->line(...), $lines);
        $worst = null;

        foreach ($results as $result) {
            if ($result['status'] !== MatchStatus::Ok && ($worst === null || $result['status']->priority() > $worst->priority())) {
                $worst = $result['status'];
            }
        }

        return ['matched' => $worst === null, 'exception_type' => $worst, 'lines' => $results];
    }

    /** $value limited to 0 … $max. */
    private function clamp(BigDecimal $value, BigDecimal $max): BigDecimal
    {
        if ($value->isNegative()) {
            return BigDecimal::zero();
        }

        return $value->isGreaterThan($max) ? $max : $value;
    }
}
