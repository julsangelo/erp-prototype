<?php

namespace App\Manufacturing;

use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\ProductionOrderOperation;
use App\Models\WorkCenter;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Weekly load per work center: hours of production orders planned in the week (Mon–Sat), per day,
 * against the effective capacity (capacity per day × efficiency). Hours = max(planned, booked).
 */
class WorkCenterLoad
{
    public const int WORK_DAYS = 6;

    /**
     * @param  array<int, int>  $workCenterIds
     * @return array<int, array{days: list<array{date: string, label: string, hours: BigDecimal}>, total: BigDecimal, capacity: BigDecimal, pct: int}>
     */
    public function forWeek(array $workCenterIds, ?CarbonImmutable $day = null): array
    {
        $monday = ($day ?? CarbonImmutable::today())->startOfWeek(CarbonImmutable::MONDAY);
        $saturday = $monday->addDays(self::WORK_DAYS - 1);
        $operations = ProductionOrderOperation::query()
            ->with('order:id,planned_date,status')
            ->whereIn('work_center_id', $workCenterIds)
            ->whereHas('order', fn ($query) => $query
                ->whereNot('status', ProductionOrderStatus::Cancelled)
                ->whereBetween('planned_date', [$monday->toDateString(), $saturday->toDateString()]))
            ->get();
        $centers = WorkCenter::query()->whereIn('id', $workCenterIds)->get()->keyBy('id');
        $result = [];

        foreach ($workCenterIds as $id) {
            $center = $centers->get($id);
            $daily = BigDecimal::of($center->capacity_hours_per_day ?? '0')
                ->multipliedBy(BigDecimal::of($center->efficiency_pct ?? '100'))
                ->dividedBy(100, 4, RoundingMode::HalfUp);
            $days = [];
            $total = BigDecimal::zero();

            for ($offset = 0; $offset < self::WORK_DAYS; $offset++) {
                $date = $monday->addDays($offset);
                $hours = BigDecimal::zero();

                foreach ($operations as $operation) {
                    if ($operation->work_center_id === $id && $operation->order?->planned_date->toDateString() === $date->toDateString()) {
                        $planned = BigDecimal::of($operation->planned_hours);
                        $actual = BigDecimal::of($operation->actual_hours);
                        $hours = $hours->plus($actual->isGreaterThan($planned) ? $actual : $planned);
                    }
                }

                $days[] = ['date' => $date->toDateString(), 'label' => $date->format('D'), 'hours' => $hours];
                $total = $total->plus($hours);
            }

            $capacity = $daily->multipliedBy(self::WORK_DAYS);
            $result[$id] = [
                'days' => $days,
                'total' => $total,
                'capacity' => $daily,
                'pct' => $capacity->isZero() ? 0 : $total->multipliedBy(100)->dividedBy($capacity, 0, RoundingMode::HalfUp)->toInt(),
            ];
        }

        return $result;
    }
}
