<?php

namespace App\Manufacturing;

use App\Inventory\Enums\CostingMethod;
use App\Manufacturing\Enums\ScrapKind;
use App\Manufacturing\Enums\VarianceCause;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderMaterial;
use App\Models\ProductionOrderOperation;
use App\Models\WorkCenter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Splits the close variance of a production order by cause.
 *
 * Standard cost output (output posted at the item's standard cost), with units = good + scrap (all units started):
 * - material usage (5181): Σ (consumed qty − qty per unit × units) × standard price of the component
 *   (its standard cost when standard-costed, else its actual issue price on this order);
 * - yield / scrap (5182): normal scrap qty × the item's standard cost (abnormal scrap is already expensed);
 * - labour efficiency (5183): applied labour − standard hours × cost per hour, per operation;
 * - overhead (5184): applied overhead − standard hours × overhead per hour, per operation;
 * - subcontract fee (5185, subcontract orders): fees charged − planned fee per unit × good output;
 * - the residual (price differences, rounding, roll-up vs standard) goes to material usage.
 * Other output: one production variance row (5185).
 *
 * Amounts are signed: > 0 unfavourable (actual above standard), < 0 favourable.
 */
class ProductionVarianceCalculator
{
    /**
     * @return list<array{cause: VarianceCause, account: string, amount: BigDecimal, detail: string|null}>
     */
    public function split(ProductionOrder $order, Item $item, BigDecimal $total): array
    {
        $total = $total->toScale(4, RoundingMode::HalfUp);

        if (! $this->isStandard($item)) {
            return $total->isZero() ? [] : [$this->row(VarianceCause::Production, $total, null)];
        }

        $good = BigDecimal::of($order->produced_qty);
        $scrap = BigDecimal::of($order->scrapped_qty);
        $units = $good->plus($scrap);
        $normalScrap = BigDecimal::zero();

        foreach ($order->outputs()->get() as $output) {
            if ($output->scrap_kind === ScrapKind::Normal) {
                $normalScrap = $normalScrap->plus($output->scrap_qty);
            }
        }

        $standard = BigDecimal::of($item->standard_cost ?? '0');
        [$usage, $usageDetail] = $this->materialUsage($order, $units);
        $yield = $normalScrap->multipliedBy($standard)->toScale(4, RoundingMode::HalfUp);
        [$labour, $overhead, $labourDetail, $overheadDetail] = $this->operations($order, $units);
        [$fee, $feeDetail] = $this->subcontractFee($order, $good);
        $residual = $total->minus($usage)->minus($yield)->minus($labour)->minus($overhead)->minus($fee);
        $precision = $item->baseUom->rounding_precision ?? 4;
        $uom = $item->baseUom->symbol ?? '';

        $rows = [
            $this->row(VarianceCause::MaterialUsage, $usage->plus($residual), $usageDetail),
            $this->row(VarianceCause::YieldScrap, $yield, $normalScrap->isZero() ? null : $this->plain($normalScrap, $precision)." {$uom} scrapped vs 0 allowed"),
            $this->row(VarianceCause::LabourEfficiency, $labour, $labourDetail),
            $this->row(VarianceCause::Overhead, $overhead, $overheadDetail),
            $this->row(VarianceCause::SubcontractFee, $fee, $feeDetail),
        ];

        return array_values(array_filter($rows, fn (array $row): bool => ! $row['amount']->isZero()));
    }

    public function isStandard(Item $item): bool
    {
        return $item->costing_method === CostingMethod::Standard && BigDecimal::of($item->standard_cost ?? '0')->isPositive();
    }

    /** @return array{0: BigDecimal, 1: string|null} */
    private function materialUsage(ProductionOrder $order, BigDecimal $units): array
    {
        $usage = BigDecimal::zero();
        $largest = null;

        foreach ($order->materials()->with('item.baseUom')->get() as $material) {
            $component = $material->item;

            if ($component === null) {
                continue;
            }

            $consumed = BigDecimal::of($material->issued_qty)->minus($material->returned_qty)->plus($material->backflushed_qty);
            $standardQty = BigDecimal::of($material->qty_per_unit)->multipliedBy($units);
            $difference = $consumed->minus($standardQty);
            $amount = $difference->multipliedBy($this->standardPrice($material, $component, $consumed))->toScale(4, RoundingMode::HalfUp);
            $usage = $usage->plus($amount);

            if (! $difference->isZero() && ($largest === null || $amount->abs()->isGreaterThan($largest[0]->abs()))) {
                $precision = $component->baseUom->rounding_precision ?? 4;
                $uom = $component->baseUom->symbol ?? '';
                $largest = [$amount, "{$component->name} ".$this->plain($consumed, $precision)." {$uom} used vs ".$this->plain($standardQty, $precision)." {$uom} standard"];
            }
        }

        return [$usage, $largest[1] ?? null];
    }

    /** Standard price of a component: its standard cost, else what this order actually paid per unit. */
    private function standardPrice(ProductionOrderMaterial $material, Item $component, BigDecimal $consumed): BigDecimal
    {
        if ($this->isStandard($component)) {
            return BigDecimal::of($component->standard_cost ?? '0');
        }

        $value = BigDecimal::of($material->issued_value)->minus($material->returned_value)->plus($material->backflushed_value);

        return $consumed->isPositive()
            ? $value->dividedBy($consumed, 6, RoundingMode::HalfUp)
            : BigDecimal::of($component->average_cost);
    }

    /** @return array{0: BigDecimal, 1: string|null} fee charged − planned fee per unit × good output (subcontract orders) */
    private function subcontractFee(ProductionOrder $order, BigDecimal $good): array
    {
        if (! $order->isSubcontract()) {
            return [BigDecimal::zero(), null];
        }

        $perUnit = BigDecimal::of((string) (($order->bom_snapshot ?? [])['external_unit_cost'] ?? '0'));
        $planned = $perUnit->multipliedBy($good)->toScale(4, RoundingMode::HalfUp);
        $charged = BigDecimal::of($order->external_cost)->toScale(4, RoundingMode::HalfUp);

        return [$charged->minus($planned), 'Fee charged '.$this->plain($charged, 2).' vs '.$this->plain($planned, 2).' planned'];
    }

    /** @return array{0: BigDecimal, 1: BigDecimal, 2: string|null, 3: string|null} */
    private function operations(ProductionOrder $order, BigDecimal $units): array
    {
        $planned = BigDecimal::of($order->planned_qty);
        $labour = BigDecimal::zero();
        $overhead = BigDecimal::zero();
        $labourDetail = null;
        $overheadDetail = null;
        $worstLabour = BigDecimal::zero();
        $worstOverhead = BigDecimal::zero();

        /** @var ProductionOrderOperation $operation */
        foreach ($order->operations()->with('workCenter')->get() as $operation) {
            $center = $operation->workCenter ?? WorkCenter::query()->findOrFail($operation->work_center_id);
            $standardHours = $planned->isZero()
                ? BigDecimal::zero()
                : BigDecimal::of($operation->planned_hours)->multipliedBy($units)->dividedBy($planned, 4, RoundingMode::HalfUp);
            $l = BigDecimal::of($operation->applied_labour)->minus($standardHours->multipliedBy($center->cost_per_hour))->toScale(4, RoundingMode::HalfUp);
            $o = BigDecimal::of($operation->applied_overhead)->minus($standardHours->multipliedBy($center->overhead_per_hour))->toScale(4, RoundingMode::HalfUp);
            $labour = $labour->plus($l);
            $overhead = $overhead->plus($o);
            $hours = $this->plain(BigDecimal::of($operation->applied_hours), 2).' h vs '.$this->plain($standardHours, 2).' h';

            if (! $l->isZero() && $l->abs()->isGreaterThan($worstLabour->abs())) {
                $worstLabour = $l;
                $labourDetail = "{$center->code} {$hours}";
            }

            if (! $o->isZero() && $o->abs()->isGreaterThan($worstOverhead->abs())) {
                $worstOverhead = $o;
                $overheadDetail = "{$center->code} absorbed ".($o->isPositive() ? 'above' : 'below')." standard ({$hours})";
            }
        }

        return [$labour, $overhead, $labourDetail, $overheadDetail];
    }

    /** @return array{cause: VarianceCause, account: string, amount: BigDecimal, detail: string|null} */
    private function row(VarianceCause $cause, BigDecimal $amount, ?string $detail): array
    {
        return ['cause' => $cause, 'account' => $cause->account(), 'amount' => $amount->toScale(4, RoundingMode::HalfUp), 'detail' => $detail];
    }

    private function plain(BigDecimal $value, int $precision): string
    {
        return (string) $value->toScale(max(0, $precision), RoundingMode::HalfUp)->strippedOfTrailingZeros();
    }
}
