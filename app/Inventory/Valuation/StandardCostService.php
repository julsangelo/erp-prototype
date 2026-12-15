<?php

namespace App\Inventory\Valuation;

use App\Accounting\ChartResolver;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\JournalStatus;
use App\Inventory\Exceptions\StockRuleException;
use App\Inventory\Format;
use App\Inventory\PostingService;
use App\Models\CostLayer;
use App\Models\InventoryJournalEntry;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemValuation;
use App\Models\StockBalance;
use App\Models\User;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Changing the standard cost of a standard cost item revalues its stock on hand at the new standard:
 * item_valuations, every stock balance and open cost layer, and one journal Dr/Cr Inventory vs 5189
 * "Standard cost revaluation" (source = the item). No stock moves. Callers check inventory.items.manage and
 * inventory.costs.view.
 */
class StandardCostService
{
    public function __construct(
        private readonly ChartResolver $chart,
        private readonly PostingService $posting,
    ) {}

    /**
     * Set a new standard cost and revalue the stock. Returns the revaluation amount (+ = stock value went up).
     */
    public function change(Item $item, string $newCost, User $by): BigDecimal
    {
        $new = BigDecimal::of($newCost)->toScale(6, RoundingMode::HalfUp);

        if (! $new->isPositive()) {
            throw new StockRuleException('The standard cost must be greater than zero.', 'standard_cost');
        }

        return DB::transaction(function () use ($item, $new, $by): BigDecimal {
            $item = Item::query()->whereKey($item->id)->lockForUpdate()->firstOrFail();
            $old = $item->standard_cost;

            if ($old !== null && BigDecimal::of($old)->isEqualTo($new)) {
                return BigDecimal::zero();
            }

            $item->standard_cost = (string) $new;
            $item->updated_by = $by->id;
            $item->save();

            return $this->revalue($item, $old, $by);
        }, attempts: 3);
    }

    /**
     * Revalue the stock of a standard cost item at its (already saved) standard cost.
     * Locks item_valuations, then the item's balances (by location, lot) – the posting lock order.
     */
    public function revalue(Item $item, ?string $oldCost, User $by): BigDecimal
    {
        if ($item->costing_method !== CostingMethod::Standard) {
            return BigDecimal::zero();
        }

        return DB::transaction(function () use ($item, $oldCost, $by): BigDecimal {
            $new = BigDecimal::of($item->standard_cost ?? '0')->toScale(6, RoundingMode::HalfUp);
            $valuation = ItemValuation::query()->where('item_id', $item->id)->lockForUpdate()->first();
            $balances = StockBalance::query()->where('item_id', $item->id)->orderBy('location_id')->orderBy('lot_key')->lockForUpdate()->get();
            $qty = BigDecimal::of($valuation->qty_on_hand ?? '0');
            $difference = BigDecimal::zero();

            if ($valuation !== null) {
                $target = $qty->isZero() ? BigDecimal::zero() : $qty->multipliedBy($new)->toScale(4, RoundingMode::HalfUp);
                $difference = $target->minus($valuation->total_value);

                if (! $difference->isZero()) {
                    $this->posting->assertPostingDate(CarbonImmutable::today(), $by, InventorySetting::current());
                }

                $valuation->total_value = (string) $target;
                $valuation->average_cost = (string) $new;
                $valuation->save();
                $this->spread(array_values($balances->all()), $new, $target);
            }

            CostLayer::query()->where('item_id', $item->id)->where('qty_remaining', '>', 0)->update(['unit_cost' => (string) $new]);
            Item::query()->whereKey($item->id)->update(['average_cost' => (string) $new]);

            $revaluation = VarianceAccounts::code(VarianceAccounts::STANDARD_REVALUATION);

            // Per-warehouse accounts: one entry per warehouse inventory account, by quantity on hand.
            foreach ($difference->isZero() ? [] : $this->chart->inventorySplit($item, $difference, $balances) as [$inventory, $part]) {
                if ($part->isZero()) {
                    continue;
                }

                [$debit, $credit] = $part->isPositive() ? [$inventory, $revaluation] : [$revaluation, $inventory];

                InventoryJournalEntry::query()->create([
                    'company_id' => $item->company_id,
                    'stock_document_id' => null,
                    'stock_move_id' => null,
                    'source_type' => $item->getMorphClass(),
                    'source_id' => $item->id,
                    'entry_date' => CarbonImmutable::today()->toDateString(),
                    'debit_account' => $debit,
                    'credit_account' => $credit,
                    'amount' => (string) $part->abs()->toScale(4),
                    'memo' => mb_substr("Standard cost {$item->sku} ".Format::cost($oldCost ?? '0').' → '.Format::cost($new), 0, 250),
                    'status' => JournalStatus::Pending,
                ]);
            }

            ActivityLogger::record('item.standard_cost_changed', $item, "Changed the standard cost of {$item->sku} to ".Format::cost($new).'; stock revalued by '.Format::money($difference).'.', [
                'before' => ['standard_cost' => $oldCost],
                'after' => ['standard_cost' => (string) $new],
                'qty_on_hand' => (string) $qty,
                'revaluation' => (string) $difference,
            ]);

            return $difference;
        }, attempts: 3);
    }

    /**
     * Balance values = qty × new standard; the last stocked balance absorbs rounding so they add up to the total.
     *
     * @param  list<StockBalance>  $balances
     */
    private function spread(array $balances, BigDecimal $standard, BigDecimal $target): void
    {
        $stocked = array_values(array_filter($balances, fn (StockBalance $balance): bool => ! BigDecimal::of($balance->qty_on_hand)->isZero()));
        $left = $target;

        foreach ($stocked as $index => $balance) {
            $value = $index === count($stocked) - 1 ? $left : BigDecimal::of($balance->qty_on_hand)->multipliedBy($standard)->toScale(4, RoundingMode::HalfUp);
            $left = $left->minus($value);
            $balance->value = (string) $value->toScale(4);
            $balance->save();
        }
    }
}
