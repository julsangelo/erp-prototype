<?php

namespace App\Purchasing;

use App\Models\PurchaseOrder;
use App\Models\PurchasingSetting;
use App\Purchasing\Enums\VatType;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Line amounts, VAT, EWT and totals of a purchase order. Pure: no database, BigDecimal only.
 *
 * amount = qty × unit_price (4 dp HALF_UP). Vatable lines carry 12% VAT; when prices include VAT
 * the amount is gross and the VAT-exclusive base is amount ÷ 1.12. EWT is withheld on the
 * VAT-exclusive base. total = Σbase + ΣVAT; net payable = total − ΣEWT.
 */
final readonly class PurchaseOrderCalculator
{
    public const string VAT_RATE = '0.12';

    private const int SCALE = 4;

    public function __construct(
        private bool $pricesIncludeVat = false,
        private bool $ewtEnabled = true,
    ) {}

    public static function forSettings(PurchasingSetting $settings): self
    {
        return new self($settings->prices_include_vat, $settings->ewt_enabled);
    }

    /** The order's own VAT basis (its snapshot), with today's EWT switch. */
    public static function forOrder(PurchaseOrder $order, PurchasingSetting $settings): self
    {
        return new self($order->prices_include_vat, $settings->ewt_enabled);
    }

    /**
     * @param  array{qty: string, unit_price: string, vat_type: VatType|string, ewt_rate?: string|null}  $line
     * @return array{amount: string, base: string, vat_amount: string, ewt_amount: string}
     */
    public function line(array $line): array
    {
        $vatType = $line['vat_type'] instanceof VatType ? $line['vat_type'] : VatType::from($line['vat_type']);
        $amount = BigDecimal::of($line['qty'])->multipliedBy($line['unit_price'])->toScale(self::SCALE, RoundingMode::HalfUp);
        $rate = BigDecimal::of(self::VAT_RATE);

        if ($vatType !== VatType::Vatable) {
            $base = $amount;
            $vat = BigDecimal::zero()->toScale(self::SCALE);
        } elseif ($this->pricesIncludeVat) {
            $base = $amount->dividedBy($rate->plus(1), self::SCALE, RoundingMode::HalfUp);
            $vat = $amount->minus($base);
        } else {
            $base = $amount;
            $vat = $amount->multipliedBy($rate)->toScale(self::SCALE, RoundingMode::HalfUp);
        }

        $ewtRate = $line['ewt_rate'] ?? null;
        $ewt = $this->ewtEnabled && $ewtRate !== null && $ewtRate !== ''
            ? $base->multipliedBy($ewtRate)->dividedBy(100, self::SCALE, RoundingMode::HalfUp)
            : BigDecimal::zero()->toScale(self::SCALE);

        return [
            'amount' => (string) $amount,
            'base' => (string) $base,
            'vat_amount' => (string) $vat,
            'ewt_amount' => (string) $ewt,
        ];
    }

    /**
     * @param  list<array{qty: string, unit_price: string, vat_type: VatType|string, ewt_rate?: string|null}>  $lines
     * @return array{lines: list<array{amount: string, base: string, vat_amount: string, ewt_amount: string}>, totals: array{subtotal: string, vatable_amount: string, zero_rated_amount: string, exempt_amount: string, vat_amount: string, total: string, ewt_amount: string, net_payable: string}}
     */
    public function calculate(array $lines): array
    {
        $zero = BigDecimal::zero()->toScale(self::SCALE);
        $sums = [
            VatType::Vatable->value => $zero,
            VatType::ZeroRated->value => $zero,
            VatType::Exempt->value => $zero,
        ];
        $vat = $zero;
        $ewt = $zero;
        $results = [];

        foreach ($lines as $line) {
            $result = $this->line($line);
            $type = $line['vat_type'] instanceof VatType ? $line['vat_type']->value : $line['vat_type'];
            $sums[$type] = $sums[$type]->plus($result['base']);
            $vat = $vat->plus($result['vat_amount']);
            $ewt = $ewt->plus($result['ewt_amount']);
            $results[] = $result;
        }

        $subtotal = $sums[VatType::Vatable->value]
            ->plus($sums[VatType::ZeroRated->value])
            ->plus($sums[VatType::Exempt->value]);
        $total = $subtotal->plus($vat);

        return [
            'lines' => $results,
            'totals' => [
                'subtotal' => (string) $subtotal,
                'vatable_amount' => (string) $sums[VatType::Vatable->value],
                'zero_rated_amount' => (string) $sums[VatType::ZeroRated->value],
                'exempt_amount' => (string) $sums[VatType::Exempt->value],
                'vat_amount' => (string) $vat,
                'total' => (string) $total,
                'ewt_amount' => (string) $ewt,
                'net_payable' => (string) $total->minus($ewt),
            ],
        ];
    }
}
