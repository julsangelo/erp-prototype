<?php

namespace App\Http\Controllers\Purchasing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Purchasing\SaveSupplierPriceRequest;
use App\Models\Company;
use App\Models\PurchasingSetting;
use App\Models\Supplier;
use App\Models\SupplierPrice;
use App\Models\User;
use App\Purchasing\Enums\PurchasingFeature;
use App\Purchasing\Enums\RecordStatus;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;

class SupplierPriceController extends Controller
{
    public function store(SaveSupplierPriceRequest $request, Supplier $supplier): RedirectResponse
    {
        $this->ensureAvailable($supplier);
        $actor = $request->user();

        $price = new SupplierPrice($request->priceAttributes());
        $price->company_id = Company::current()->id;
        $price->supplier_id = $supplier->id;
        $price->status = RecordStatus::Active;
        $price->created_by = $actor instanceof User ? $actor->id : null;
        $price->updated_by = $price->created_by;
        $price->save();

        ActivityLogger::record('supplier_price.created', $price, "Added a price for {$supplier->name}.", [
            'after' => $this->snapshot($price),
        ]);

        Inertia::flash('message', 'Price added.');

        return to_route('purchasing.suppliers.show', $supplier);
    }

    public function update(SaveSupplierPriceRequest $request, SupplierPrice $price): RedirectResponse
    {
        $supplier = $this->supplierOf($price);
        $this->ensureAvailable($supplier);
        $actor = $request->user();

        DB::transaction(function () use ($request, $price, $actor): void {
            $price = SupplierPrice::query()->whereKey($price->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($price);

            $price->fill($request->priceAttributes());
            $price->updated_by = $actor instanceof User ? $actor->id : null;
            $price->save();

            $after = $this->snapshot($price->refresh());

            if ($before !== $after) {
                ActivityLogger::record('supplier_price.updated', $price, 'Updated a supplier price.', [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Price saved.');

        return to_route('purchasing.suppliers.show', $supplier);
    }

    public function archive(Request $request, SupplierPrice $price): RedirectResponse
    {
        Gate::authorize('purchasing.suppliers.manage');
        $supplier = $this->supplierOf($price);
        $this->ensureAvailable($supplier);
        $actor = $request->user();

        DB::transaction(function () use ($price, $actor): void {
            $price = SupplierPrice::query()->whereKey($price->id)->lockForUpdate()->firstOrFail();

            if ($price->status === RecordStatus::Archived) {
                return;
            }

            $price->status = RecordStatus::Archived;
            $price->updated_by = $actor instanceof User ? $actor->id : null;
            $price->save();

            ActivityLogger::record('supplier_price.archived', $price, 'Archived a supplier price.', [
                'before' => ['status' => RecordStatus::Active->value],
                'after' => ['status' => RecordStatus::Archived->value],
            ]);
        }, attempts: 3);

        Inertia::flash('message', 'Price archived.');

        return to_route('purchasing.suppliers.show', $supplier);
    }

    private function supplierOf(SupplierPrice $price): Supplier
    {
        abort_unless($price->company_id === Company::current()->id, 404);

        return Supplier::query()->where('company_id', $price->company_id)->findOrFail($price->supplier_id);
    }

    private function ensureAvailable(Supplier $supplier): void
    {
        abort_unless($supplier->company_id === Company::current()->id, 404);
        abort_unless(PurchasingSetting::current()->enabled(PurchasingFeature::SupplierPriceLists), 404);
    }

    /** @return array<string, mixed> */
    private function snapshot(SupplierPrice $price): array
    {
        return [
            'item_id' => $price->item_id,
            'supplier_sku' => $price->supplier_sku,
            'uom_id' => $price->uom_id,
            'min_qty' => $price->min_qty,
            'unit_price' => $price->unit_price,
            'currency' => $price->currency,
            'valid_from' => $price->valid_from->toDateString(),
            'valid_to' => $price->valid_to?->toDateString(),
            'lead_time_days' => $price->lead_time_days,
            'status' => $price->status->value,
        ];
    }
}
