<?php

namespace App\Purchasing;

use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\Uom;
use App\Purchasing\Enums\RecordStatus;
use Carbon\CarbonInterface;

class SupplierPriceResolver
{
    /**
     * The lowest valid list price of a supplier for an item in a unit: active, valid on the date,
     * and with a minimum quantity the ordered quantity reaches. Ties go to the higher minimum quantity.
     */
    public function bestPrice(Supplier $supplier, Item $item, Uom $uom, string $qty, CarbonInterface $date): ?SupplierPrice
    {
        $day = $date->toDateString();

        return SupplierPrice::query()
            ->where('company_id', Company::current()->id)
            ->where('supplier_id', $supplier->id)
            ->where('item_id', $item->id)
            ->where('uom_id', $uom->id)
            ->where('status', RecordStatus::Active)
            ->whereDate('valid_from', '<=', $day)
            ->where(fn ($query) => $query->whereNull('valid_to')->orWhereDate('valid_to', '>=', $day))
            ->where('min_qty', '<=', $qty)
            ->orderBy('unit_price')
            ->orderByDesc('min_qty')
            ->orderBy('id')
            ->first();
    }
}
