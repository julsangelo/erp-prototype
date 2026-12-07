<?php

namespace App\Purchasing;

use App\Models\BlanketAgreementLine;
use App\Models\Company;
use App\Models\Item;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\Uom;
use App\Purchasing\Enums\BlanketAgreementStatus;
use App\Purchasing\Enums\RecordStatus;
use Brick\Math\BigDecimal;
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

    /**
     * The price to prefill: an active, in-date blanket agreement line of the supplier beats the price list
     * (while blanket agreements are on and the qty fits its minimum call-off and remaining quantity).
     * Agreement prices use the same VAT basis as the PO they are drawn on (its prices_include_vat snapshot),
     * exactly like supplier price lists; nothing converts between the two.
     *
     * @return array{unit_price: string, source: 'agreement'|'price_list', agreement_line_id: int|null}|null
     */
    public function resolve(Supplier $supplier, Item $item, Uom $uom, string $qty, CarbonInterface $date): ?array
    {
        $agreement = $this->agreementLine($supplier, $item, $uom, $qty, $date);

        if ($agreement !== null) {
            return ['unit_price' => $agreement->unit_price, 'source' => 'agreement', 'agreement_line_id' => $agreement->id];
        }

        $price = $this->bestPrice($supplier, $item, $uom, $qty, $date);

        return $price === null ? null : ['unit_price' => $price->unit_price, 'source' => 'price_list', 'agreement_line_id' => null];
    }

    /** The cheapest active, in-date agreement line a call-off of this qty could draw on. */
    public function agreementLine(Supplier $supplier, Item $item, Uom $uom, string $qty, CarbonInterface $date): ?BlanketAgreementLine
    {
        if (! app(AgreementCallOffs::class)->enabled()) {
            return null;
        }

        $day = $date->toDateString();
        $quantity = BigDecimal::of($qty);

        return BlanketAgreementLine::query()
            ->with('agreement')
            ->where('item_id', $item->id)
            ->where('uom_id', $uom->id)
            ->whereHas('agreement', fn ($query) => $query
                ->where('company_id', Company::current()->id)
                ->where('supplier_id', $supplier->id)
                ->where('status', BlanketAgreementStatus::Active)
                ->whereDate('valid_from', '<=', $day)
                ->whereDate('valid_to', '>=', $day))
            ->orderBy('unit_price')
            ->orderBy('id')
            ->get()
            ->first(fn (BlanketAgreementLine $line): bool => ($line->min_call_off_qty === null || $quantity->isGreaterThanOrEqualTo($line->min_call_off_qty))
                && $quantity->isLessThanOrEqualTo($line->remaining()));
    }
}
