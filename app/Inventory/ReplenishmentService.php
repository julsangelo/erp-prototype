<?php

namespace App\Inventory;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use App\Inventory\Enums\LocationType;
use App\Inventory\Enums\ReplenishBy;
use App\Models\Company;
use App\Models\ReorderRule;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;

/**
 * Reorder suggestions per warehouse: projected = on hand + incoming − reserved; when projected < min,
 * suggested = max − projected rounded UP to the rule's multiple.
 */
class ReplenishmentService
{
    /**
     * @return list<array{rule: ReorderRule, on_hand: BigDecimal, incoming: BigDecimal, reserved: BigDecimal, projected: BigDecimal, suggested: BigDecimal}>
     */
    public function suggestions(?int $warehouseId = null): array
    {
        $companyId = Company::current()->id;
        $rules = ReorderRule::query()
            ->with(['item.baseUom', 'warehouse'])
            ->where('company_id', $companyId)
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->orderBy('id')
            ->get();

        if ($rules->isEmpty()) {
            return [];
        }

        $itemIds = $rules->pluck('item_id')->unique()->all();
        $stock = DB::table('stock_balances')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->where('locations.type', LocationType::Internal->value)
            ->whereIn('stock_balances.item_id', $itemIds)
            ->groupBy('stock_balances.item_id', 'locations.warehouse_id')
            ->selectRaw('stock_balances.item_id, locations.warehouse_id, SUM(stock_balances.qty_on_hand) as on_hand, SUM(stock_balances.qty_reserved) as reserved')
            ->get()
            ->keyBy(fn (object $row): string => $row->item_id.':'.$row->warehouse_id);

        $incoming = DB::table('stock_document_lines')
            ->join('stock_documents', 'stock_documents.id', '=', 'stock_document_lines.document_id')
            ->join('locations', 'locations.id', '=', 'stock_document_lines.to_location_id')
            ->where('stock_documents.company_id', $companyId)
            ->whereIn('stock_document_lines.item_id', $itemIds)
            ->where(fn ($query) => $query
                ->where(fn ($receipts) => $receipts
                    ->where('stock_documents.doc_type', DocumentType::Receipt->value)
                    ->whereIn('stock_documents.status', [DocumentStatus::Draft->value, DocumentStatus::ForApproval->value]))
                ->orWhere(fn ($transfers) => $transfers
                    ->where('stock_documents.doc_type', DocumentType::Transfer->value)
                    ->where('stock_documents.status', DocumentStatus::InTransit->value)))
            ->groupBy('stock_document_lines.item_id', 'locations.warehouse_id')
            ->selectRaw('stock_document_lines.item_id, locations.warehouse_id, SUM(stock_document_lines.qty_base) as qty')
            ->get()
            ->keyBy(fn (object $row): string => $row->item_id.':'.$row->warehouse_id);

        $rows = [];

        foreach ($rules as $rule) {
            $key = $rule->item_id.':'.$rule->warehouse_id;
            $onHand = BigDecimal::of((string) ($stock->get($key)->on_hand ?? '0'));
            $reserved = BigDecimal::of((string) ($stock->get($key)->reserved ?? '0'));
            $in = BigDecimal::of((string) ($incoming->get($key)->qty ?? '0'));
            $projected = $onHand->plus($in)->minus($reserved);
            $suggested = self::suggest($rule->min_qty, $rule->max_qty, $rule->multiple, $projected);

            if ($suggested === null) {
                continue;
            }

            $rows[] = [
                'rule' => $rule,
                'on_hand' => $onHand,
                'incoming' => $in,
                'reserved' => $reserved,
                'projected' => $projected,
                'suggested' => $suggested,
            ];
        }

        return $rows;
    }

    public function countBelowMin(): int
    {
        return count($this->suggestions());
    }

    /** Suggested quantity, or null when projected stock is not below the minimum. */
    public static function suggest(string $min, string $max, string $multiple, BigDecimal $projected): ?BigDecimal
    {
        if (! $projected->isLessThan($min)) {
            return null;
        }

        $need = BigDecimal::of($max)->minus($projected);

        if ($need->isNegativeOrZero()) {
            return null;
        }

        $step = BigDecimal::of($multiple);

        if ($step->isNegativeOrZero()) {
            return $need;
        }

        return $need->dividedBy($step, 0, RoundingMode::Ceiling)->multipliedBy($step);
    }

    public static function isMake(ReorderRule $rule): bool
    {
        return $rule->replenish_by === ReplenishBy::Production;
    }
}
