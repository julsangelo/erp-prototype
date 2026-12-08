<?php

namespace App\Inventory\Planning;

use App\Manufacturing\Enums\BomStatus;
use App\Models\Item;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes items.low_level_code for a company from its ACTIVE BOMs (every line, phantom lines included).
 * Called whenever a BOM is activated (which archives the previous version).
 */
class LowLevelCodeService
{
    /** @return array<int, int> item id => new low-level code (items in a BOM structure only) */
    public function recompute(int $companyId): array
    {
        $children = [];

        DB::table('bom_lines')
            ->join('boms', 'boms.id', '=', 'bom_lines.bom_id')
            ->where('boms.company_id', $companyId)
            ->where('boms.status', BomStatus::Active->value)
            ->orderBy('boms.item_id')
            ->get(['boms.item_id', 'bom_lines.component_item_id'])
            ->each(function (object $row) use (&$children): void {
                $children[(int) $row->item_id][] = (int) $row->component_item_id;
            });

        $levels = LowLevelCodes::compute($children);

        Item::query()->where('company_id', $companyId)->whereNotIn('id', array_keys($levels))->where('low_level_code', '!=', 0)->update(['low_level_code' => 0]);

        foreach (collect($levels)->groupBy(fn (int $level): int => $level, true) as $level => $ids) {
            Item::query()->where('company_id', $companyId)->whereIn('id', $ids->keys()->all())->where('low_level_code', '!=', $level)->update(['low_level_code' => $level]);
        }

        return $levels;
    }
}
