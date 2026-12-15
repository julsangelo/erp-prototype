<?php

namespace App\Http\Controllers\Inventory;

use App\Accounting\AccountingException;
use App\Accounting\AccountMapper;
use App\Accounting\ChartAccountRule;
use App\Accounting\Enums\MappingScope;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Inventory\Concerns\SetupPages;
use App\Inventory\AccountResolver;
use App\Inventory\Enums\AccountRole;
use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Models\AccountRoleMapping;
use App\Models\Company;
use App\Models\GlAccount;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings › Item categories: tree with item counts, policy defaults and GL accounts that inherit
 * category → parent → company default (AccountResolver). Accounts are picked from the chart of accounts; the
 * category columns stay in step with the account mapping.
 */
class ItemCategoryController extends Controller
{
    use SetupPages;

    /** Account roles a category can override, in display order. */
    private const array ACCOUNT_ROLES = [
        'inventory' => 'Inventory',
        'cogs' => 'Cost of goods sold',
        'grni' => 'Goods received not invoiced',
        'adjustment' => 'Inventory adjustment',
        'loss' => 'Inventory loss / scrap',
        'wip' => 'Work in progress',
    ];

    public function __construct(private readonly AccountResolver $accounts) {}

    public function index(Request $request): Response
    {
        Gate::authorize('inventory.settings.manage');
        $companyId = Company::current()->id;
        $categories = ItemCategory::query()->where('company_id', $companyId)->orderBy('name')->get()->keyBy('id');
        $direct = Item::query()
            ->where('company_id', $companyId)
            ->whereNotNull('category_id')
            ->selectRaw('category_id, count(*) as aggregate')
            ->groupBy('category_id')
            ->pluck('aggregate', 'category_id')
            ->map(fn ($count): int => (int) $count);
        $rows = $this->treeRows($categories, $direct->all());
        $selectedId = filter_var($request->query('category'), FILTER_VALIDATE_INT);
        $selected = $categories->get($selectedId === false ? ($rows[0]['id'] ?? 0) : $selectedId);
        $defaults = InventorySetting::current()->defaultAccounts();

        return Inertia::render('inventory/setup/categories', [
            'categories' => $rows,
            'selected' => $selected === null ? null : $this->details($selected, $categories, $rows),
            'accounts' => $selected === null ? [] : $this->accountRows($selected, $categories),
            'companyAccounts' => array_map(
                fn (string $role, string $label): array => ['role' => $role, 'label' => $label, 'code' => $defaults[$role]],
                array_keys(self::ACCOUNT_ROLES),
                self::ACCOUNT_ROLES,
            ),
            // Chart pickers per role: postable accounts of the types the role accepts.
            'chartAccounts' => array_combine(array_keys(self::ACCOUNT_ROLES), array_map(fn (string $role): array => ChartAccountRule::options($role), array_keys(self::ACCOUNT_ROLES))),
            'options' => [
                'costingMethods' => array_map(fn (CostingMethod $method): array => ['value' => $method->value, 'label' => $method->label(), 'available' => $method->isAvailable()], CostingMethod::cases()),
                'removalStrategies' => array_map(fn (RemovalStrategy $strategy): array => ['value' => $strategy->value, 'label' => $strategy->label()], RemovalStrategy::cases()),
                'trackings' => array_map(fn (Tracking $tracking): array => ['value' => $tracking->value, 'label' => $tracking->label()], Tracking::cases()),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $companyId = Company::current()->id;
        $this->normaliseCode($request);
        $data = $request->validate($this->rules($companyId, null));

        $category = DB::transaction(function () use ($request, $data, $companyId): ItemCategory {
            $category = new ItemCategory(['company_id' => $companyId]);
            $category->fill($this->attributes($data, null));
            $category->created_by = $this->actorId($request);
            $category->save();
            $this->saveAccountMappings($category, $data, $request);

            ActivityLogger::record('item_category.created', $category, "Created item category {$category->code}.", ['after' => $this->snapshot($category)]);

            return $category;
        }, attempts: 3);

        Inertia::flash('message', "Category {$category->name} created.");

        return to_route('inventory.categories.index', ['category' => $category->id]);
    }

    public function update(Request $request, ItemCategory $category): RedirectResponse
    {
        $this->normaliseCode($request);
        $data = $request->validate([
            ...$this->rules(Company::current()->id, $category),
            'status' => ['required', Rule::enum(RecordStatus::class)],
        ]);

        DB::transaction(function () use ($request, $data, $category): void {
            $category = ItemCategory::query()->whereKey($category->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($category);
            $status = RecordStatus::from($this->text($data['status']));

            if ($status === RecordStatus::Archived && $category->status === RecordStatus::Active) {
                if (Item::query()->where('category_id', $category->id)->where('status', RecordStatus::Active)->exists()) {
                    $this->fail('status', 'Move the active items to another category before deactivating this one.');
                }

                if (ItemCategory::query()->where('parent_id', $category->id)->where('status', RecordStatus::Active)->exists()) {
                    $this->fail('status', 'Deactivate the sub-categories first.');
                }
            }

            $category->fill([...$this->attributes($data, $category), 'status' => $status]);
            $category->updated_by = $this->actorId($request);
            $category->save();
            $this->saveAccountMappings($category, $data, $request);
            $after = $this->snapshot($category);

            if ($before !== $after) {
                ActivityLogger::record('item_category.updated', $category, "Updated item category {$category->code}.", ['before' => $before, 'after' => $after]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Category saved.');

        return to_route('inventory.categories.index', ['category' => $category->id]);
    }

    /** @return array<string, list<mixed>> */
    private function rules(int $companyId, ?ItemCategory $category): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'code' => ['required', 'string', 'max:30', 'regex:/^[A-Za-z0-9][A-Za-z0-9._-]*$/', Rule::unique('item_categories', 'code')->where('company_id', $companyId)->ignore($category?->id)],
            'parent_id' => ['nullable', 'integer', Rule::exists('item_categories', 'id')->where('company_id', $companyId)],
            'default_costing_method' => ['nullable', Rule::enum(CostingMethod::class)->only(CostingMethod::available())],
            'removal_strategy' => ['nullable', Rule::enum(RemovalStrategy::class)],
            'default_tracking' => ['nullable', Rule::enum(Tracking::class)],
            'shelf_life_days' => ['nullable', 'integer', 'min:0', 'max:36500'],
        ];

        foreach (array_keys(self::ACCOUNT_ROLES) as $role) {
            $saved = $category === null ? null : $this->directAccountCode($category->id, $role);
            $rules[$role.'_account'] = ['nullable', 'string', 'max:30', new ChartAccountRule($role, is_string($saved) ? $saved : null)];
        }

        return $rules;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data, ?ItemCategory $category): array
    {
        $parentId = isset($data['parent_id']) ? (int) $data['parent_id'] : null;

        if ($category !== null && $parentId !== null && in_array($parentId, $this->subtreeIds($category), true)) {
            $this->fail('parent_id', 'A category cannot sit inside itself or one of its sub-categories.');
        }

        $attributes = [
            'name' => $this->text($data['name']),
            'code' => strtoupper($this->text($data['code'])),
            'parent_id' => $parentId,
            'default_costing_method' => $this->nullableText($data['default_costing_method'] ?? null),
            'removal_strategy' => $this->nullableText($data['removal_strategy'] ?? null),
            'default_tracking' => $this->nullableText($data['default_tracking'] ?? null),
            'shelf_life_days' => isset($data['shelf_life_days']) ? (int) $data['shelf_life_days'] : null,
        ];

        return $attributes;
    }

    /** @return list<int> */
    private function subtreeIds(ItemCategory $category): array
    {
        $ids = [$category->id];
        $frontier = [$category->id];

        while ($frontier !== []) {
            $frontier = array_values(array_diff(
                ItemCategory::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                $ids,
            ));
            $ids = [...$ids, ...$frontier];
        }

        return $ids;
    }

    /**
     * @param  Collection<int, ItemCategory>  $categories
     * @param  array<int, int>  $direct  category id => items directly in it
     * @return list<array{id: int, parent_id: int|null, name: string, code: string, depth: int, item_count: int, status: string}>
     */
    private function treeRows(Collection $categories, array $direct): array
    {
        $children = $categories->groupBy(fn (ItemCategory $category): int => $category->parent_id !== null && $categories->has($category->parent_id) ? $category->parent_id : 0);
        $rows = [];
        $walk = function (int $parentId, int $depth, array $path) use (&$walk, &$rows, $children, $direct): int {
            $total = 0;

            foreach ($children->get($parentId, collect()) as $category) {
                if (in_array($category->id, $path, true)) {
                    continue;
                }

                $index = count($rows);
                $rows[] = [];
                $count = ($direct[$category->id] ?? 0) + $walk($category->id, $depth + 1, [...$path, $category->id]);
                $total += $count;
                $rows[$index] = [
                    'id' => $category->id,
                    'parent_id' => $category->parent_id,
                    'name' => $category->name,
                    'code' => $category->code,
                    'depth' => $depth,
                    'item_count' => $count,
                    'status' => $category->status->value,
                ];
            }

            return $total;
        };
        $walk(0, 0, []);

        /** @var list<array{id: int, parent_id: int|null, name: string, code: string, depth: int, item_count: int, status: string}> $rows */
        return $rows;
    }

    /**
     * @param  Collection<int, ItemCategory>  $categories
     * @param  list<array{id: int, parent_id: int|null, name: string, code: string, depth: int, item_count: int, status: string}>  $rows
     * @return array<string, mixed>
     */
    private function details(ItemCategory $category, Collection $categories, array $rows): array
    {
        $parent = $category->parent_id === null ? null : $categories->get($category->parent_id);
        $row = collect($rows)->firstWhere('id', $category->id);
        $details = [
            'id' => $category->id,
            'name' => $category->name,
            'code' => $category->code,
            'parent_id' => $category->parent_id,
            'parent_name' => $parent?->name,
            'default_costing_method' => $category->default_costing_method?->value,
            'removal_strategy' => $category->removal_strategy?->value,
            'default_tracking' => $category->default_tracking?->value,
            'shelf_life_days' => $category->shelf_life_days,
            'status' => $category->status->value,
            'item_count' => $row['item_count'] ?? 0,
        ];

        foreach (array_keys(self::ACCOUNT_ROLES) as $role) {
            $details[$role.'_account'] = $this->directAccountCode($category->id, $role);
        }

        return $details;
    }

    /**
     * @param  Collection<int, ItemCategory>  $categories
     * @return list<array{role: string, label: string, code: string, source: string, source_label: string}>
     */
    private function accountRows(ItemCategory $category, Collection $categories): array
    {
        $rows = [];

        foreach (self::ACCOUNT_ROLES as $role => $label) {
            try {
                $resolved = $this->accounts->forCategory($category, AccountRole::from($role));
            } catch (AccountingException) {
                $rows[] = ['role' => $role, 'label' => $label, 'code' => '', 'source' => 'company', 'source_label' => 'No account mapped'];

                continue;
            }

            $rows[] = [
                'role' => $role,
                'label' => $label,
                'code' => $resolved['code'],
                'source' => $resolved['source'],
                'source_label' => match ($resolved['source']) {
                    'category' => 'Set here',
                    'parent' => 'From '.$this->definingAncestor($category, $role.'_account', $categories),
                    'company' => 'Company default',
                },
            ];
        }

        return $rows;
    }

    /** @param  Collection<int, ItemCategory>  $categories */
    private function definingAncestor(ItemCategory $category, string $column, Collection $categories): string
    {
        $seen = [$category->id];
        $current = $category->parent_id === null ? null : $categories->get($category->parent_id);

        while ($current !== null && ! in_array($current->id, $seen, true)) {
            $role = null;
            foreach (array_keys(self::ACCOUNT_ROLES) as $candidate) {
                if ($column === $candidate.'_account') {
                    $role = $candidate;
                    break;
                }
            }
            $value = $role === null ? null : $this->directAccountCode($current->id, $role);

            if ($value !== null && $value !== '') {
                return $current->name;
            }

            $seen[] = $current->id;
            $current = $current->parent_id === null ? null : $categories->get($current->parent_id);
        }

        return 'parent';
    }

    /** @return array<string, mixed> */
    private function snapshot(ItemCategory $category): array
    {
        $snapshot = [
            'name' => $category->name,
            'code' => $category->code,
            'parent_id' => $category->parent_id,
            'default_costing_method' => $category->default_costing_method?->value,
            'removal_strategy' => $category->removal_strategy?->value,
            'default_tracking' => $category->default_tracking?->value,
            'shelf_life_days' => $category->shelf_life_days,
            'status' => $category->status->value,
        ];

        foreach (array_keys(self::ACCOUNT_ROLES) as $role) {
            $snapshot[$role.'_account'] = $this->directAccountCode($category->id, $role);
        }

        return $snapshot;
    }

    private function directAccountCode(int $categoryId, string $role): ?string
    {
        $mapped = AccountRoleMapping::query()->with('account')
            ->where('company_id', Company::current()->id)->where('role', $role)
            ->where('scope_type', MappingScope::ItemCategory)->where('scope_id', $categoryId)
            ->first()?->account?->code;

        if ($mapped !== null || ! Schema::hasColumn('item_categories', $role.'_account')) {
            return $mapped;
        }

        return ItemCategory::query()->whereKey($categoryId)->value($role.'_account');
    }

    /** @param array<string, mixed> $data */
    private function saveAccountMappings(ItemCategory $category, array $data, Request $request): void
    {
        foreach (array_keys(self::ACCOUNT_ROLES) as $role) {
            $code = $this->nullableText($data[$role.'_account'] ?? null);
            $account = $code === null ? null : GlAccount::query()->where('company_id', $category->company_id)->where('code', $code)->first();
            $mappingExists = AccountRoleMapping::query()->where('company_id', $category->company_id)->where('role', $role)
                ->where('scope_type', MappingScope::ItemCategory)->where('scope_id', $category->id)->exists();
            $legacyCode = Schema::hasColumn('item_categories', $role.'_account')
                ? ItemCategory::query()->whereKey($category->id)->value($role.'_account')
                : null;

            // Keep an unchanged pre-chart value readable without turning a legacy wrong-type code into a new mapping.
            if (! $mappingExists && $account !== null && $code === $legacyCode && app(AccountMapper::class)->refusal($role, $account) !== null) {
                continue;
            }

            app(AccountMapper::class)->set($category->company_id, $role, MappingScope::ItemCategory, $category->id, $account, $this->actorId($request));
        }
    }
}
