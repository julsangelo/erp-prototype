<?php

namespace App\Purchasing;

use App\Models\Company;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Purchasing\Enums\RecordStatus;

/**
 * Price list rows of a supplier for the supplier page.
 */
final class SupplierPriceList
{
    /**
     * @return list<array{id: int, item_id: int, item_label: string, supplier_sku: string|null, uom_id: int, uom_symbol: string, min_qty: string, unit_price: string, currency: string, valid_from: string, valid_to: string|null, lead_time_days: int|null, status: string, is_current: bool}>
     */
    public static function rows(Supplier $supplier): array
    {
        $today = now()->toDateString();

        return array_values(SupplierPrice::query()
            ->where('company_id', Company::current()->id)
            ->where('supplier_id', $supplier->id)
            ->with(['item:id,sku,name', 'uom:id,symbol'])
            ->orderBy('status')
            ->orderBy('item_id')
            ->orderBy('min_qty')
            ->orderBy('id')
            ->get()
            ->map(fn (SupplierPrice $price): array => [
                'id' => $price->id,
                'item_id' => $price->item_id,
                'item_label' => $price->item === null ? '' : $price->item->sku.' '.$price->item->name,
                'supplier_sku' => $price->supplier_sku,
                'uom_id' => $price->uom_id,
                'uom_symbol' => $price->uom->symbol,
                'min_qty' => (string) Decimal::trim($price->min_qty),
                'unit_price' => (string) Decimal::trim($price->unit_price),
                'currency' => $price->currency,
                'valid_from' => $price->valid_from->toDateString(),
                'valid_to' => $price->valid_to?->toDateString(),
                'lead_time_days' => $price->lead_time_days,
                'status' => $price->status->value,
                'is_current' => $price->status === RecordStatus::Active
                    && $price->valid_from->toDateString() <= $today
                    && ($price->valid_to === null || $price->valid_to->toDateString() >= $today),
            ])
            ->all());
    }
}
