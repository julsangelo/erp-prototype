<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\SetupPages;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Format;
use App\Models\Company;
use App\Models\Item;
use App\Models\ItemUomConversion;
use App\Models\StockDocumentLine;
use App\Models\Uom;
use App\Models\UomCategory;
use App\Support\ActivityLogger;
use Brick\Math\BigDecimal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Units of measure: units per category, item-specific conversions and the conversion check.
 */
class UomController extends Controller
{
    use SetupPages;

    public function index(): Response
    {
        Gate::authorize('inventory.settings.manage');
        $companyId = Company::current()->id;
        $units = Uom::query()->with('category')->where('company_id', $companyId)->get()
            ->sortBy(fn (Uom $uom): string => ($uom->category->name ?? '').'|'.($uom->is_reference ? '0' : '1').'|'.$uom->name)
            ->values();
        $inUse = $this->unitsInUse(array_values($units->pluck('id')->map(fn ($id): int => (int) $id)->all()));

        return Inertia::render('inventory/setup/uoms', [
            'categories' => UomCategory::query()->where('company_id', $companyId)->orderBy('name')->get()
                ->map(fn (UomCategory $category): array => ['id' => $category->id, 'name' => $category->name])->values()->all(),
            'units' => $units->map(fn (Uom $uom): array => [
                'id' => $uom->id,
                'category_id' => $uom->category_id,
                'category' => $uom->category->name ?? '',
                'name' => $uom->name,
                'symbol' => $uom->symbol,
                'ratio' => Format::raw($uom->ratio),
                'rounding_precision' => $uom->rounding_precision,
                'is_reference' => $uom->is_reference,
                'barcode' => $uom->barcode,
                'status' => $uom->status->value,
                'in_use' => in_array($uom->id, $inUse, true),
            ])->all(),
            'conversions' => ItemUomConversion::query()
                ->with(['item.baseUom', 'uom'])
                ->where('company_id', $companyId)
                ->get()
                ->sortBy(fn (ItemUomConversion $conversion): string => ($conversion->item->sku ?? '').'|'.($conversion->uom->symbol ?? ''))
                ->map(fn (ItemUomConversion $conversion): array => [
                    'id' => $conversion->id,
                    'item_id' => $conversion->item_id,
                    'item' => $conversion->item?->label() ?? '',
                    'uom_id' => $conversion->uom_id,
                    'uom' => $conversion->uom->name ?? '',
                    'uom_symbol' => $conversion->uom->symbol ?? '',
                    'factor' => Format::raw($conversion->factor_to_base),
                    'base_symbol' => $conversion->item?->baseUom->symbol ?? '',
                    'is_purchase' => $conversion->is_purchase,
                    'is_sales' => $conversion->is_sales,
                    'barcode' => $conversion->barcode,
                    'in_use' => $this->conversionInUse($conversion),
                ])->values()->all(),
            'items' => Item::query()
                ->where('company_id', $companyId)
                ->where('status', RecordStatus::Active)
                ->orderBy('sku')
                ->get(['id', 'sku', 'name', 'base_uom_id'])
                ->map(fn (Item $item): array => ['id' => $item->id, 'sku' => $item->sku, 'name' => $item->name, 'base_uom_id' => $item->base_uom_id])
                ->values()->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Company::current()->id;
        $data = $request->validate([
            'category_id' => ['required', 'integer', Rule::exists('uom_categories', 'id')->where('company_id', $companyId)],
            ...$this->unitRules($companyId, null),
        ]);

        $uom = DB::transaction(function () use ($request, $data, $companyId): Uom {
            $categoryId = (int) $data['category_id'];
            $isReference = ! Uom::query()->where('category_id', $categoryId)->where('is_reference', true)->exists();

            if ($isReference && BigDecimal::of($this->text($data['ratio']))->compareTo(1) !== 0) {
                $this->fail('ratio', 'The first unit of a category is its base: its ratio must be 1.');
            }

            $uom = new Uom([
                'company_id' => $companyId,
                'category_id' => $categoryId,
                'name' => $this->text($data['name']),
                'symbol' => $this->text($data['symbol']),
                'ratio' => $this->text($data['ratio']),
                'rounding_precision' => (int) $data['rounding_precision'],
                'is_reference' => $isReference,
                'barcode' => $this->nullableText($data['barcode'] ?? null),
            ]);
            $uom->created_by = $this->actorId($request);
            $uom->save();

            ActivityLogger::record('uom.created', $uom, "Created unit {$uom->symbol}.", ['after' => $this->unitSnapshot($uom)]);

            return $uom;
        }, attempts: 3);

        Inertia::flash('message', "Unit {$uom->symbol} created.");

        return to_route('inventory.uoms.index');
    }

    public function update(Request $request, Uom $uom): RedirectResponse
    {
        $data = $request->validate([
            ...$this->unitRules(Company::current()->id, $uom),
            'status' => ['required', Rule::enum(RecordStatus::class)],
        ]);

        DB::transaction(function () use ($request, $data, $uom): void {
            $uom = Uom::query()->whereKey($uom->id)->lockForUpdate()->firstOrFail();
            $before = $this->unitSnapshot($uom);
            $inUse = $this->unitsInUse([$uom->id]) !== [];
            $ratio = $this->text($data['ratio']);
            $precision = (int) $data['rounding_precision'];
            $status = RecordStatus::from($this->text($data['status']));

            if (BigDecimal::of($ratio)->compareTo(BigDecimal::of($uom->ratio)) !== 0) {
                if ($uom->is_reference) {
                    $this->fail('ratio', 'The base unit of a category always has ratio 1.');
                }

                if ($inUse) {
                    $this->fail('ratio', "{$uom->symbol} is in use: its ratio can no longer change. Add a new unit instead.");
                }
            }

            if ($precision !== $uom->rounding_precision && $inUse) {
                $this->fail('rounding_precision', "{$uom->symbol} is in use: its rounding can no longer change.");
            }

            if ($status === RecordStatus::Archived && $uom->status === RecordStatus::Active) {
                if ($uom->is_reference) {
                    $this->fail('status', 'The base unit of a category cannot be deactivated.');
                }

                $usedByItems = Item::query()
                    ->where('status', RecordStatus::Active)
                    ->where(fn ($query) => $query->where('base_uom_id', $uom->id)->orWhere('purchase_uom_id', $uom->id)->orWhere('sales_uom_id', $uom->id))
                    ->exists();

                if ($usedByItems) {
                    $this->fail('status', "Active items still use {$uom->symbol}.");
                }
            }

            $uom->fill([
                'name' => $this->text($data['name']),
                'symbol' => $this->text($data['symbol']),
                'ratio' => $ratio,
                'rounding_precision' => $precision,
                'barcode' => $this->nullableText($data['barcode'] ?? null),
                'status' => $status,
            ]);
            $uom->updated_by = $this->actorId($request);
            $uom->save();
            $after = $this->unitSnapshot($uom);

            if ($before !== $after) {
                ActivityLogger::record('uom.updated', $uom, "Updated unit {$uom->symbol}.", ['before' => $before, 'after' => $after]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Unit saved.');

        return to_route('inventory.uoms.index');
    }

    public function storeConversion(Request $request): RedirectResponse
    {
        $companyId = Company::current()->id;
        $data = $request->validate([
            'item_id' => ['required', 'integer', Rule::exists('items', 'id')->where('company_id', $companyId)],
            'uom_id' => ['required', 'integer', Rule::exists('uoms', 'id')->where('company_id', $companyId)],
            ...$this->conversionRules($companyId, null),
        ]);

        $conversion = DB::transaction(function () use ($data, $companyId): ItemUomConversion {
            $item = Item::query()->with('baseUom')->findOrFail((int) $data['item_id']);
            $uom = Uom::query()->findOrFail((int) $data['uom_id']);

            if ($uom->id === $item->base_uom_id) {
                $this->fail('uom_id', "{$uom->symbol} is the base unit of {$item->sku}.");
            }

            if (ItemUomConversion::query()->where('item_id', $item->id)->where('uom_id', $uom->id)->exists()) {
                $this->fail('uom_id', "{$item->sku} already has a conversion for {$uom->symbol}.");
            }

            $conversion = new ItemUomConversion([
                'company_id' => $companyId,
                'item_id' => $item->id,
                'uom_id' => $uom->id,
                'factor_to_base' => $this->text($data['factor_to_base']),
                'is_purchase' => (bool) ($data['is_purchase'] ?? false),
                'is_sales' => (bool) ($data['is_sales'] ?? false),
                'barcode' => $this->nullableText($data['barcode'] ?? null),
            ]);
            $conversion->save();

            ActivityLogger::record('uom_conversion.created', $item, "Added conversion 1 {$uom->symbol} = {$conversion->factor_to_base} {$item->baseUom?->symbol} for {$item->sku}.", [
                'after' => $this->conversionSnapshot($conversion),
            ]);

            return $conversion;
        }, attempts: 3);

        Inertia::flash('message', 'Conversion added.');

        return to_route('inventory.uoms.index');
    }

    public function updateConversion(Request $request, ItemUomConversion $conversion): RedirectResponse
    {
        $data = $request->validate($this->conversionRules(Company::current()->id, $conversion));

        DB::transaction(function () use ($data, $conversion): void {
            $conversion = ItemUomConversion::query()->with(['item', 'uom'])->whereKey($conversion->id)->lockForUpdate()->firstOrFail();
            $before = $this->conversionSnapshot($conversion);
            $factor = $this->text($data['factor_to_base']);

            if (BigDecimal::of($factor)->compareTo(BigDecimal::of($conversion->factor_to_base)) !== 0 && $this->conversionInUse($conversion)) {
                $this->fail('factor_to_base', 'This conversion is used on stock documents: its factor can no longer change.');
            }

            $conversion->fill([
                'factor_to_base' => $factor,
                'is_purchase' => (bool) ($data['is_purchase'] ?? false),
                'is_sales' => (bool) ($data['is_sales'] ?? false),
                'barcode' => $this->nullableText($data['barcode'] ?? null),
            ]);
            $conversion->save();
            $after = $this->conversionSnapshot($conversion);

            if ($before !== $after && $conversion->item !== null) {
                ActivityLogger::record('uom_conversion.updated', $conversion->item, "Updated the {$conversion->uom?->symbol} conversion of {$conversion->item->sku}.", [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Conversion saved.');

        return to_route('inventory.uoms.index');
    }

    /** @return array<string, list<mixed>> */
    private function unitRules(int $companyId, ?Uom $uom): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'symbol' => ['required', 'string', 'max:20', Rule::unique('uoms', 'symbol')->where('company_id', $companyId)->ignore($uom?->id)],
            'ratio' => ['required', 'numeric', 'gt:0', 'decimal:0,8', 'max:9999999999'],
            'rounding_precision' => ['required', 'integer', 'min:0', 'max:4'],
            'barcode' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return array<string, list<mixed>> */
    private function conversionRules(int $companyId, ?ItemUomConversion $conversion): array
    {
        return [
            'factor_to_base' => ['required', 'numeric', 'gt:0', 'decimal:0,8', 'max:9999999999'],
            'is_purchase' => ['boolean'],
            'is_sales' => ['boolean'],
            'barcode' => ['nullable', 'string', 'max:100', Rule::unique('item_uom_conversions', 'barcode')->where('company_id', $companyId)->ignore($conversion?->id)],
        ];
    }

    /**
     * Units referenced by items, conversions or document lines.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    private function unitsInUse(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $used = collect()
            ->merge(Item::query()->whereIn('base_uom_id', $ids)->pluck('base_uom_id'))
            ->merge(Item::query()->whereIn('purchase_uom_id', $ids)->pluck('purchase_uom_id'))
            ->merge(Item::query()->whereIn('sales_uom_id', $ids)->pluck('sales_uom_id'))
            ->merge(ItemUomConversion::query()->whereIn('uom_id', $ids)->pluck('uom_id'))
            ->merge(StockDocumentLine::query()->whereIn('uom_id', $ids)->distinct()->pluck('uom_id'));

        return array_values($used->map(fn ($id): int => (int) $id)->unique()->all());
    }

    private function conversionInUse(ItemUomConversion $conversion): bool
    {
        return StockDocumentLine::query()->where('item_id', $conversion->item_id)->where('uom_id', $conversion->uom_id)->exists();
    }

    /** @return array<string, mixed> */
    private function unitSnapshot(Uom $uom): array
    {
        return [
            'category_id' => $uom->category_id,
            'name' => $uom->name,
            'symbol' => $uom->symbol,
            'ratio' => Format::raw($uom->ratio),
            'rounding_precision' => $uom->rounding_precision,
            'is_reference' => $uom->is_reference,
            'barcode' => $uom->barcode,
            'status' => $uom->status->value,
        ];
    }

    /** @return array<string, mixed> */
    private function conversionSnapshot(ItemUomConversion $conversion): array
    {
        return [
            'item_id' => $conversion->item_id,
            'uom_id' => $conversion->uom_id,
            'factor_to_base' => Format::raw($conversion->factor_to_base),
            'is_purchase' => $conversion->is_purchase,
            'is_sales' => $conversion->is_sales,
            'barcode' => $conversion->barcode,
        ];
    }
}
