<?php

namespace App\Inventory\Planning;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * MRP-lite gross-to-net in weekly buckets. Pure: no database, no clock (today is passed in).
 *
 * - Buckets start on the Monday of today's week; demand and receipts before it fall into bucket 1 (past due),
 *   anything after the horizon is ignored.
 * - Items are processed by low-level code (computed from the component map), so a parent's planned releases
 *   are final before its components are netted.
 * - Per bucket: projected = previous projected + scheduled receipts − gross. Below safety stock →
 *   net = safety − projected, planned receipt = net sized by the lot-sizing rule, projected += planned receipt.
 * - Planned release = planned receipt offset by the lead time in whole weeks (rounded up). A release that
 *   would fall before this week is released now and flagged late; one in this week is flagged release now.
 * - Make items explode their planned releases × qty per (scrap included, phantoms already flattened) into
 *   the components' gross requirement in the same bucket.
 * - Existing supply is checked against need: not needed within the horizon → cancel; needed in another
 *   week → reschedule.
 *
 * @phpstan-type Bucket array{week_start: CarbonImmutable, gross: string, scheduled_receipts: string, projected_on_hand: string, net: string, planned_receipt: string, planned_release: string}
 * @phpstan-type PlannedOrder array{item_id: int, type: PlannedOrderType, qty: string, release_date: CarbonImmutable, due_date: CarbonImmutable, exception: PlanningException|null, exception_note: string|null, level: int}
 * @phpstan-type SupplyMessage array{item_id: int, type: PlannedOrderType, qty: string, due_date: CarbonImmutable, source_type: string, source_id: int, exception: PlanningException, exception_note: string, level: int}
 * @phpstan-type PlanResult array{weeks: list<CarbonImmutable>, levels: array<int, int>, buckets: array<int, list<Bucket>>, orders: list<PlannedOrder>, supply: list<SupplyMessage>}
 */
final class PlanningEngine
{
    /**
     * @param  list<PlanningItem>  $items
     * @return PlanResult
     */
    public function plan(CarbonImmutable $today, int $horizon, array $items): array
    {
        $today = $today->startOfDay();
        $start = $today->startOfWeek(CarbonInterface::MONDAY);
        $horizon = max(1, $horizon);
        $weeks = [];

        for ($week = 0; $week < $horizon; $week++) {
            $weeks[] = $start->addWeeks($week);
        }

        $byId = [];

        foreach ($items as $item) {
            $byId[$item->id] = $item;
        }

        foreach ($items as $item) {
            foreach (array_keys($item->components) as $componentId) {
                $byId[$componentId] ??= new PlanningItem(id: $componentId);
            }
        }

        $levels = LowLevelCodes::compute(array_map(fn (PlanningItem $item): array => array_keys($item->components), $byId));
        $gross = [];

        foreach ($byId as $id => $item) {
            $gross[$id] = $this->zeros($horizon);

            foreach ($item->demand as $demand) {
                $bucket = $this->bucket($start, $demand['date'], $horizon);

                if ($bucket !== null) {
                    $gross[$id][$bucket] = $gross[$id][$bucket]->plus($demand['qty']);
                }
            }
        }

        $ids = array_keys($byId);
        usort($ids, fn (int $a, int $b): int => [$levels[$a] ?? 0, $a] <=> [$levels[$b] ?? 0, $b]);
        $result = ['weeks' => $weeks, 'levels' => $levels, 'buckets' => [], 'orders' => [], 'supply' => []];

        foreach ($ids as $id) {
            $item = $byId[$id];
            $level = $levels[$id] ?? 0;
            $type = $item->make ? PlannedOrderType::Make : PlannedOrderType::Buy;
            $safety = BigDecimal::of($item->safetyStock);
            $scheduled = $this->zeros($horizon);
            $receipts = [];

            foreach ($item->receipts as $receipt) {
                $bucket = $this->bucket($start, $receipt['date'], $horizon);

                if ($bucket === null || ! BigDecimal::of($receipt['qty'])->isPositive()) {
                    continue;
                }

                $scheduled[$bucket] = $scheduled[$bucket]->plus($receipt['qty']);
                $receipts[] = $receipt + ['bucket' => $bucket];
            }

            $projected = BigDecimal::of($item->available);
            $releases = $this->zeros($horizon);
            $rows = [];

            for ($week = 0; $week < $horizon; $week++) {
                $before = $projected->plus($scheduled[$week])->minus($gross[$id][$week]);
                $net = BigDecimal::zero();
                $receipt = BigDecimal::zero();

                if ($before->isLessThan($safety)) {
                    $net = $safety->minus($before);
                    $receipt = $this->lotSize($item, $net);
                }

                $projected = $before->plus($receipt);
                $rows[$week] = [$net, $receipt, $projected];

                if ($receipt->isPositive()) {
                    $release = $week - $item->leadTimeWeeks();
                    $releases[max(0, $release)] = $releases[max(0, $release)]->plus($receipt);
                    $result['orders'][] = $this->order($item, $type, $level, $receipt, $release, $weeks[$week], $weeks, $today);
                }
            }

            $result['buckets'][$id] = array_map(fn (int $week): array => [
                'week_start' => $weeks[$week],
                'gross' => $this->str($gross[$id][$week]),
                'scheduled_receipts' => $this->str($scheduled[$week]),
                'projected_on_hand' => $this->str($rows[$week][2]),
                'net' => $this->str($rows[$week][0]),
                'planned_receipt' => $this->str($rows[$week][1]),
                'planned_release' => $this->str($releases[$week]),
            ], range(0, $horizon - 1));

            array_push($result['supply'], ...$this->supplyMessages($item, $type, $level, $receipts, $gross[$id], $weeks));

            if ($item->make) {
                foreach ($releases as $week => $qty) {
                    if (! $qty->isPositive()) {
                        continue;
                    }

                    foreach ($item->components as $componentId => $perUnit) {
                        $gross[$componentId][$week] = $gross[$componentId][$week]->plus($qty->multipliedBy($perUnit)->toScale(4, RoundingMode::Up));
                    }
                }
            }
        }

        return $result;
    }

    /** Planned receipt for a net requirement under the item's lot-sizing rule, rounded up to the UoM precision. */
    public function lotSize(PlanningItem $item, BigDecimal $net): BigDecimal
    {
        $qty = match ($item->lotSizing) {
            LotSizing::Fixed => $this->roundUpTo($net, BigDecimal::of($item->lotSize ?? '0')),
            LotSizing::MoqMultiple => $this->roundUpTo(BigDecimal::max($net, BigDecimal::of($item->moq ?? '0')), BigDecimal::of($item->multiple ?? '0')),
            LotSizing::LotForLot => $net,
        };

        return $qty->toScale(max(0, min(4, $item->precision)), RoundingMode::Ceiling)->toScale(4);
    }

    private function roundUpTo(BigDecimal $qty, BigDecimal $step): BigDecimal
    {
        return $step->isPositive() ? $qty->dividedBy($step, 0, RoundingMode::Ceiling)->multipliedBy($step) : $qty;
    }

    /**
     * @param  list<CarbonImmutable>  $weeks
     * @return PlannedOrder
     */
    private function order(PlanningItem $item, PlannedOrderType $type, int $level, BigDecimal $qty, int $release, CarbonImmutable $due, array $weeks, CarbonImmutable $today): array
    {
        $exception = null;
        $note = null;

        if ($release < 0) {
            $late = max(1, $item->leadTimeDays - (int) $today->diffInDays($due, false));
            $exception = PlanningException::Late;
            $note = "Late by {$late} d";
        } elseif ($release === 0) {
            $exception = PlanningException::ReleaseNow;
        }

        return [
            'item_id' => $item->id,
            'type' => $type,
            'qty' => $this->str($qty),
            'release_date' => $release <= 0 ? $today : $weeks[$release],
            'due_date' => $due,
            'exception' => $exception,
            'exception_note' => $note,
            'level' => $level,
        ];
    }

    /**
     * The k-th scheduled receipt (by date) is first needed when stock plus the earlier receipts falls below safety.
     *
     * @param  list<array{date: CarbonImmutable, qty: string, source_type: string, source_id: int, bucket: int}>  $receipts
     * @param  array<int, BigDecimal>  $gross
     * @param  list<CarbonImmutable>  $weeks
     * @return list<SupplyMessage>
     */
    private function supplyMessages(PlanningItem $item, PlannedOrderType $type, int $level, array $receipts, array $gross, array $weeks): array
    {
        usort($receipts, fn (array $a, array $b): int => [$a['bucket'], $a['date'], $a['source_id']] <=> [$b['bucket'], $b['date'], $b['source_id']]);
        $safety = BigDecimal::of($item->safetyStock);
        $cover = BigDecimal::of($item->available);
        $cumulative = [];
        $running = BigDecimal::zero();

        foreach ($gross as $week => $qty) {
            $running = $running->plus($qty);
            $cumulative[$week] = $running;
        }

        $messages = [];

        foreach ($receipts as $receipt) {
            $need = null;

            foreach ($cumulative as $week => $demand) {
                if ($cover->minus($demand)->isLessThan($safety)) {
                    $need = $week;

                    break;
                }
            }

            $cover = $cover->plus($receipt['qty']);
            [$exception, $note] = match (true) {
                $need === null => [PlanningException::Cancel, 'Not needed within the horizon'],
                $need > $receipt['bucket'] => [PlanningException::Reschedule, 'Move out to '.self::weekLabel($weeks[$need])],
                $need < $receipt['bucket'] => [PlanningException::Reschedule, 'Needed in '.self::weekLabel($weeks[$need])],
                default => [null, null],
            };

            if ($exception === null) {
                continue;
            }

            $messages[] = [
                'item_id' => $item->id,
                'type' => $type,
                'qty' => $this->str(BigDecimal::of($receipt['qty'])),
                'due_date' => $receipt['date'],
                'source_type' => $receipt['source_type'],
                'source_id' => $receipt['source_id'],
                'exception' => $exception,
                'exception_note' => $note,
                'level' => $level,
            ];
        }

        return $messages;
    }

    public static function weekLabel(CarbonInterface $week): string
    {
        return 'Wk '.$week->isoWeek();
    }

    /** Bucket index of a date: before the first week → 0 (past due), after the horizon → null. */
    private function bucket(CarbonImmutable $start, CarbonImmutable $date, int $horizon): ?int
    {
        $days = (int) floor($start->diffInDays($date->startOfDay(), false));
        $bucket = $days < 0 ? 0 : intdiv($days, 7);

        return $bucket < $horizon ? $bucket : null;
    }

    /** @return list<BigDecimal> */
    private function zeros(int $horizon): array
    {
        return array_fill(0, $horizon, BigDecimal::zero());
    }

    private function str(BigDecimal $value): string
    {
        return (string) $value->toScale(4, RoundingMode::HalfUp);
    }
}
