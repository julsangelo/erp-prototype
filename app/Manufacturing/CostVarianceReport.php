<?php

namespace App\Manufacturing;

use App\Inventory\Valuation\VarianceAccounts;
use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Models\Company;
use App\Models\InventoryJournalEntry;
use App\Models\Item;
use App\Models\ProductionOrder;
use App\Models\ProductionOrderVariance;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Standard against actual for production orders closed in a month.
 * Signs follow the variance accounts: variance > 0 = unfavourable (actual above standard).
 *
 * @phpstan-type OrderRow array{order: ProductionOrder, standard: BigDecimal, actual: BigDecimal, variance: BigDecimal}
 */
class CostVarianceReport
{
    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} first and last day of a YYYY-MM period */
    public static function bounds(string $period): array
    {
        $start = CarbonImmutable::createFromFormat('Y-m-d', $period.'-01') ?: CarbonImmutable::today()->startOfMonth();
        $start = $start->startOfMonth();

        return [$start, $start->endOfMonth()];
    }

    /** @return Collection<int, ProductionOrder> */
    public function orders(string $period, ?int $itemId, ?int $workCenterId): Collection
    {
        [$from, $to] = self::bounds($period);

        return ProductionOrder::query()
            ->with(['item.baseUom', 'variances'])
            ->where('company_id', Company::current()->id)
            ->where('status', ProductionOrderStatus::Closed)
            ->whereBetween('closed_at', [$from->startOfDay(), $to->endOfDay()])
            ->when($itemId !== null, fn (Builder $query) => $query->where('item_id', $itemId))
            ->when($workCenterId !== null, fn (Builder $query) => $query->whereHas('operations', fn (Builder $operations) => $operations->where('work_center_id', $workCenterId)))
            ->orderByDesc('closed_at')
            ->orderByDesc('id')
            ->get();
    }

    /** @return OrderRow */
    public function row(ProductionOrder $order): array
    {
        $standard = BigDecimal::of($order->output_value);
        $variance = BigDecimal::of($order->variance);

        return ['order' => $order, 'standard' => $standard, 'actual' => $standard->plus($variance), 'variance' => $variance];
    }

    /**
     * @param  Collection<int, ProductionOrder>  $orders
     * @return array{standard: BigDecimal, actual: BigDecimal, variance: BigDecimal, percent: BigDecimal|null, count: int}
     */
    public function totals(Collection $orders): array
    {
        $standard = BigDecimal::zero();
        $variance = BigDecimal::zero();

        foreach ($orders as $order) {
            $row = $this->row($order);
            $standard = $standard->plus($row['standard']);
            $variance = $variance->plus($row['variance']);
        }

        return [
            'standard' => $standard,
            'actual' => $standard->plus($variance),
            'variance' => $variance,
            'percent' => $standard->isZero() ? null : $variance->multipliedBy(100)->dividedBy($standard, 2, RoundingMode::HalfUp),
            'count' => $orders->count(),
        ];
    }

    /** Purchase price variance booked in the period (> 0 unfavourable), optionally for one item's receipts. */
    public function purchasePriceVariance(string $period, ?int $itemId): BigDecimal
    {
        [$from, $to] = self::bounds($period);
        $ppv = VarianceAccounts::code(VarianceAccounts::PPV);
        $base = fn () => InventoryJournalEntry::query()
            ->where('company_id', Company::current()->id)
            ->whereBetween('entry_date', [$from->toDateString(), $to->toDateString()])
            ->when($itemId !== null, fn (Builder $query) => $query->whereHas('move', fn (Builder $move) => $move->where('item_id', $itemId)));

        $debit = BigDecimal::of((string) ($base()->where('debit_account', $ppv)->sum('amount') ?: '0'));
        $credit = BigDecimal::of((string) ($base()->where('credit_account', $ppv)->sum('amount') ?: '0'));

        return $debit->minus($credit);
    }

    /** Standard cost per unit used for the order's output: the item's standard cost, else the planned cost. */
    public function standardUnitCost(ProductionOrder $order, ?Item $item): BigDecimal
    {
        if ($item !== null && app(ProductionVarianceCalculator::class)->isStandard($item)) {
            return BigDecimal::of($item->standard_cost ?? '0');
        }

        return BigDecimal::of((string) ($order->bom_snapshot['planned_unit_cost'] ?? '0'));
    }

    /** @return Collection<int, ProductionOrderVariance> */
    public function breakdown(ProductionOrder $order): Collection
    {
        return $order->variances()->orderBy('id')->get();
    }
}
