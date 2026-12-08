<?php

namespace App\Purchasing;

use App\Inventory\Enums\RecordStatus as ItemStatus;
use App\Models\Company;
use App\Models\Item;

/**
 * Item picker data for purchasing forms: active purchasable items with the units they can be bought in
 * (the base unit plus the item's conversions).
 */
final class PurchasableItemOptions
{
    /**
     * @return list<array{id: int, sku: string, name: string, base_uom_id: int, uoms: list<array{id: int, symbol: string}>}>
     */
    public static function all(): array
    {
        $items = Item::query()
            ->where('company_id', Company::current()->id)
            ->where('is_purchasable', true)
            ->where('status', ItemStatus::Active)
            ->with(['baseUom', 'conversions.uom'])
            ->orderBy('sku')
            ->get();

        $options = [];

        foreach ($items as $item) {
            $uoms = [];

            if ($item->baseUom !== null) {
                $uoms[$item->baseUom->id] = ['id' => $item->baseUom->id, 'symbol' => $item->baseUom->symbol];
            }

            foreach ($item->conversions as $conversion) {
                if ($conversion->uom !== null) {
                    $uoms[$conversion->uom->id] = ['id' => $conversion->uom->id, 'symbol' => $conversion->uom->symbol];
                }
            }

            $options[] = [
                'id' => $item->id,
                'sku' => $item->sku,
                'name' => $item->name,
                'base_uom_id' => $item->base_uom_id,
                'uoms' => array_values($uoms),
            ];
        }

        return $options;
    }
}
