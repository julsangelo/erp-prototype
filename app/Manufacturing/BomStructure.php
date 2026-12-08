<?php

namespace App\Manufacturing;

use App\Manufacturing\Enums\Consumption;
use App\Models\Bom;
use App\Models\Item;
use App\Models\WorkCenter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * Multi-level BOM logic: phantom explosion (requirements per output unit) and the cost roll-up.
 *
 * @phpstan-type Requirement array{item_id: int, qty_per_unit: BigDecimal, consumption: Consumption, sub_bom_id: int|null}
 * @phpstan-type RollUp array{materials: BigDecimal, labour: BigDecimal, overhead: BigDecimal, byproducts: BigDecimal, total: BigDecimal, net: BigDecimal, per_unit: BigDecimal, output_base: BigDecimal, labour_hours: BigDecimal}
 */
class BomStructure
{
    public function __construct(private readonly BomService $boms) {}

    /**
     * Component requirements per ONE output base unit, scrap included. Phantom lines are replaced by the
     * components of the phantom item's active BOM; components with their own active BOM are sub-assemblies.
     * Duplicate items are merged (manual wins over backflush).
     *
     * @return list<Requirement>
     */
    public function requirements(Bom $bom): array
    {
        $merged = [];

        foreach ($this->explode($bom, BigDecimal::one(), [$bom->item_id => true]) as $requirement) {
            $key = $requirement['item_id'];

            if (! isset($merged[$key])) {
                $merged[$key] = $requirement;

                continue;
            }

            $merged[$key]['qty_per_unit'] = $merged[$key]['qty_per_unit']->plus($requirement['qty_per_unit']);

            if ($requirement['consumption'] === Consumption::Manual) {
                $merged[$key]['consumption'] = Consumption::Manual;
            }
        }

        return array_values($merged);
    }

    /**
     * @param  array<int, true>  $seen
     * @return list<Requirement>
     */
    private function explode(Bom $bom, BigDecimal $factor, array $seen): array
    {
        $bom->loadMissing('lines');
        $outputBase = $this->boms->outputBase($bom);

        if ($outputBase->isZero()) {
            return [];
        }

        $requirements = [];

        foreach ($bom->lines as $line) {
            $perUnit = BigDecimal::of($line->qty_base)
                ->multipliedBy(BigDecimal::one()->plus(BigDecimal::of($line->scrap_pct)->dividedBy(100, 6, RoundingMode::HalfUp)))
                ->dividedBy($outputBase, 12, RoundingMode::HalfUp)
                ->multipliedBy($factor);
            $child = isset($seen[$line->component_item_id]) ? null : BomService::activeFor($line->component_item_id);

            if ($line->is_phantom && $child !== null) {
                array_push($requirements, ...$this->explode($child, $perUnit, $seen + [$line->component_item_id => true]));

                continue;
            }

            $requirements[] = [
                'item_id' => $line->component_item_id,
                'qty_per_unit' => $perUnit,
                'consumption' => $line->consumption,
                'sub_bom_id' => $child?->id,
            ];
        }

        return $requirements;
    }

    /**
     * Cost per batch: materials at the components' moving average (roll-up of their own BOM when the average is 0),
     * labour and overhead from the operations, by-products credited at NRV.
     *
     * @param  array<int, true>  $seen
     * @return RollUp
     */
    public function rollUp(Bom $bom, array $seen = []): array
    {
        $bom->loadMissing(['lines.component', 'operations', 'outputs']);
        $seen[$bom->item_id] = true;
        $materials = BigDecimal::zero();

        foreach ($bom->lines as $line) {
            $qty = BigDecimal::of($line->qty_base)
                ->multipliedBy(BigDecimal::one()->plus(BigDecimal::of($line->scrap_pct)->dividedBy(100, 6, RoundingMode::HalfUp)));
            $materials = $materials->plus($qty->multipliedBy($this->unitCost($line->component, $line->component_item_id, $seen)));
        }

        $labour = BigDecimal::zero();
        $overhead = BigDecimal::zero();
        $hours = BigDecimal::zero();
        $centers = WorkCenter::query()->whereIn('id', $bom->operations->pluck('work_center_id'))->get()->keyBy('id');

        foreach ($bom->operations as $operation) {
            $center = $centers->get($operation->work_center_id);
            $hours = $hours->plus($operation->hours_per_batch);

            if ($center !== null) {
                $labour = $labour->plus(BigDecimal::of($operation->hours_per_batch)->multipliedBy($center->cost_per_hour));
                $overhead = $overhead->plus(BigDecimal::of($operation->hours_per_batch)->multipliedBy($center->overhead_per_hour));
            }
        }

        $byproducts = BigDecimal::zero();

        foreach ($bom->outputs as $output) {
            $byproducts = $byproducts->plus(BigDecimal::of($output->qty_base)->multipliedBy($output->cost_share_nrv));
        }

        $total = $materials->plus($labour)->plus($overhead);
        $net = $total->minus($byproducts);
        $outputBase = $this->boms->outputBase($bom);

        return [
            'materials' => $materials->toScale(4, RoundingMode::HalfUp),
            'labour' => $labour->toScale(4, RoundingMode::HalfUp),
            'overhead' => $overhead->toScale(4, RoundingMode::HalfUp),
            'byproducts' => $byproducts->toScale(4, RoundingMode::HalfUp),
            'total' => $total->toScale(4, RoundingMode::HalfUp),
            'net' => $net->toScale(4, RoundingMode::HalfUp),
            'per_unit' => $outputBase->isZero() ? BigDecimal::zero() : $net->dividedBy($outputBase, 6, RoundingMode::HalfUp),
            'output_base' => $outputBase,
            'labour_hours' => $hours,
        ];
    }

    /** @param  array<int, true>  $seen */
    private function unitCost(?Item $component, int $componentId, array $seen): BigDecimal
    {
        $average = BigDecimal::of($component->average_cost ?? '0');

        if ($average->isPositive() || isset($seen[$componentId])) {
            return $average;
        }

        $child = BomService::activeFor($componentId);

        return $child === null ? $average : $this->rollUp($child, $seen)['per_unit'];
    }
}
