<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\InventoryPages;
use App\Http\Requests\Inventory\SaveItemFamilyRequest;
use App\Inventory\Enums\Feature;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Inventory\Format;
use App\Inventory\StockFigures;
use App\Inventory\Variants\ItemFamilyService;
use App\Manufacturing\BomService;
use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemAttribute;
use App\Models\ItemCategory;
use App\Models\ItemFamily;
use App\Models\Uom;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Variant families (feature `variants`; the route group answers 404 while it is off). */
class ItemFamilyController extends Controller
{
    use InventoryPages;

    public function __construct(private readonly ItemFamilyService $families, private readonly StockFigures $figures) {}

    public function index(Request $request): Response|RedirectResponse
    {
        Gate::authorize('inventory.items.view');

        $filters = $this->pageFilters($request);
        $paginator = ItemFamily::query()
            ->with(['category:id,name', 'itemAttributes.values'])
            ->withCount('variants')
            ->where('company_id', Company::current()->id)
            ->when($filters['search'] !== '', fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereLike('code', '%'.$filters['search'].'%')
                ->orWhereLike('name', '%'.$filters['search'].'%')))
            ->orderBy('code')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        if ($paginator->currentPage() > $paginator->lastPage()) {
            return to_route('inventory.families.index', [...$filters, 'page' => $paginator->lastPage()]);
        }

        return Inertia::render('inventory/families/index', [
            'filters' => $filters,
            'families' => $paginator->through(fn (ItemFamily $family): array => [
                'id' => $family->id,
                'code' => $family->code,
                'name' => $family->name,
                'category' => $family->category?->name,
                'variants_count' => $family->variants_count,
                'attributes' => $family->itemAttributes->map(fn (ItemAttribute $attribute): string => $attribute->name.' ('.$attribute->values->count().')')->values()->all(),
                'status' => $family->status->value,
            ]),
            'options' => $this->options(),
            'pageSizes' => $this->pageSizes,
            'can' => ['manage' => Gate::allows('inventory.items.manage')],
        ]);
    }

    public function show(ItemFamily $family): Response
    {
        Gate::authorize('inventory.items.view');
        $this->own($family);

        $family->load(['category:id,name', 'baseUom:id,symbol,rounding_precision', 'itemAttributes.values']);
        $costs = $this->canSeeCosts();
        $variants = Item::query()
            ->with(['baseUom:id,symbol,rounding_precision', 'attributeValues.itemAttribute'])
            ->where('family_id', $family->id)
            ->orderBy('sku')
            ->get();
        $figures = $this->figures->forItems($variants->pluck('id')->map(fn ($id): int => (int) $id)->all());
        $showBom = InventorySetting::current()->enabled(Feature::Manufacturing) && Gate::allows('manufacturing.view');
        $precision = $family->baseUom->rounding_precision ?? 4;

        return Inertia::render('inventory/families/show', [
            'family' => [
                'id' => $family->id,
                'code' => $family->code,
                'name' => $family->name,
                'item_class' => $family->item_class->value,
                'item_class_label' => $family->item_class->label(),
                'category_id' => $family->category_id,
                'category' => $family->category?->name,
                'base_uom_id' => $family->base_uom_id,
                'base_uom' => $family->baseUom->symbol ?? '',
                'tracking' => $family->tracking->value,
                'tracking_label' => $family->tracking->label(),
                'removal_strategy' => $family->removal_strategy->value,
                'removal_label' => $family->removal_strategy->label(),
                'status' => $family->status->value,
            ],
            'attributes' => $family->itemAttributes->map(fn (ItemAttribute $attribute): array => [
                'id' => $attribute->id,
                'name' => $attribute->name,
                'values' => $attribute->values->map(fn ($value): array => ['id' => $value->id, 'value' => $value->value, 'code' => $value->code])->values()->all(),
            ])->values()->all(),
            'matrix' => $this->families->matrix($family),
            'variants' => $variants->map(function (Item $item) use ($figures, $showBom, $costs, $precision): array {
                $bom = $showBom ? BomService::activeFor($item->id) : null;
                $byAttribute = [];

                foreach ($item->attributeValues as $value) {
                    $byAttribute['a'.$value->attribute_id] = $value->value;
                }

                return [
                    'id' => $item->id,
                    'sku' => $item->sku,
                    'name' => $item->name,
                    'label' => $item->variantLabel() ?? '—',
                    'values' => (object) $byAttribute,
                    'barcode' => $item->barcode,
                    'bom' => $bom === null ? null : ['id' => $bom->id, 'code' => $bom->code, 'version' => $bom->version],
                    'standard_cost' => $costs ? ($item->standard_cost === null ? null : Format::cost($item->standard_cost)) : null,
                    'on_hand' => Format::qty($figures[$item->id]['on_hand'], $item->baseUom->rounding_precision ?? $precision),
                    'base_uom' => $item->baseUom->symbol ?? '',
                    'status' => $item->status->value,
                ];
            })->values()->all(),
            'options' => $this->options(),
            'can' => [
                'manage' => Gate::allows('inventory.items.manage'),
                'costs' => $costs,
                'bom' => $showBom,
            ],
        ]);
    }

    public function store(SaveItemFamilyRequest $request): RedirectResponse
    {
        $family = $this->families->create($this->actor($request), $request->familyData());
        Inertia::flash('message', "Family {$family->code} created. Add attributes, then create variants.");

        return to_route('inventory.families.show', $family);
    }

    public function update(SaveItemFamilyRequest $request, ItemFamily $family): RedirectResponse
    {
        $this->own($family);
        $this->families->update($this->actor($request), $family, $request->familyData());
        Inertia::flash('message', 'Family saved.');

        return to_route('inventory.families.show', $family);
    }

    public function storeAttribute(Request $request, ItemFamily $family): RedirectResponse
    {
        Gate::authorize('inventory.items.manage');
        $this->own($family);
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $this->families->addAttribute($this->actor($request), $family, trim($data['name']));
        Inertia::flash('message', 'Attribute added.');

        return to_route('inventory.families.show', $family);
    }

    public function storeValue(Request $request, ItemFamily $family, ItemAttribute $attribute): RedirectResponse
    {
        Gate::authorize('inventory.items.manage');
        $this->own($family);
        $data = $request->validate([
            'value' => ['required', 'string', 'max:60'],
            'code' => ['nullable', 'string', 'max:20', 'regex:/^[A-Za-z0-9]+$/'],
        ]);
        $this->families->addValue($this->actor($request), $family, $attribute, trim($data['value']), $data['code'] ?? null);
        Inertia::flash('message', 'Value added.');

        return to_route('inventory.families.show', $family);
    }

    public function storeVariants(Request $request, ItemFamily $family): RedirectResponse
    {
        Gate::authorize('inventory.items.manage');
        $this->own($family);
        $data = $request->validate([
            'combinations' => ['required', 'array', 'min:1', 'max:'.ItemFamilyService::MAX_PER_REQUEST],
            'combinations.*' => ['required', 'array', 'min:1', 'max:'.ItemFamilyService::MAX_ATTRIBUTES],
            'combinations.*.*' => ['required', 'integer'],
        ]);
        $created = $this->families->createVariants($this->actor($request), $family, array_values(array_map(
            fn (array $ids): array => array_map('intval', array_values($ids)),
            $data['combinations'],
        )));
        Inertia::flash('message', $created->isEmpty() ? 'Those variants already exist.' : "Created {$created->count()} variant(s).");

        return to_route('inventory.families.show', $family);
    }

    private function own(ItemFamily $family): void
    {
        abort_unless($family->company_id === Company::current()->id, 404);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }

    /** @return array<string, array<int, array<string, mixed>>> */
    private function options(): array
    {
        $companyId = Company::current()->id;
        $enum = fn (array $cases): array => array_map(fn ($case): array => ['value' => $case->value, 'label' => $case->label()], $cases);
        $settings = InventorySetting::current();

        return [
            'categories' => ItemCategory::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('name')->get()
                ->map(fn (ItemCategory $category): array => ['id' => $category->id, 'name' => $category->name])->values()->all(),
            'uoms' => Uom::query()->where('company_id', $companyId)->where('status', RecordStatus::Active)->orderBy('symbol')->get()
                ->map(fn (Uom $uom): array => ['id' => $uom->id, 'symbol' => $uom->symbol, 'name' => $uom->name])->values()->all(),
            'itemClasses' => $enum(ItemClass::cases()),
            'trackings' => $enum(array_values(array_filter(
                Tracking::cases(),
                fn (Tracking $tracking): bool => $tracking === Tracking::None
                    || ($tracking === Tracking::Lot && $settings->enabled(Feature::Lots))
                    || ($tracking === Tracking::Serial && $settings->enabled(Feature::Serials)),
            ))),
            'removalStrategies' => $enum(RemovalStrategy::cases()),
        ];
    }
}
