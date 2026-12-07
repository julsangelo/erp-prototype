<?php

namespace App\Inventory\Variants;

use App\Models\Company;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemAttribute;
use App\Models\ItemAttributeValue;
use App\Models\ItemFamily;
use App\Models\User;
use App\Support\ActivityLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Item families: attributes and values, the combination matrix and variant creation.
 * A variant is a full item that copies the family defaults; its SKU is the family code plus the value codes.
 */
class ItemFamilyService
{
    /** Most combinations one request may create. */
    public const int MAX_PER_REQUEST = 100;

    /** Attribute values added to a family, per attribute. */
    public const int MAX_VALUES = 30;

    public const int MAX_ATTRIBUTES = 4;

    /** @param  array<string, mixed>  $data */
    public function create(User $actor, array $data): ItemFamily
    {
        $family = new ItemFamily($data);
        $family->company_id = Company::current()->id;
        $family->created_by = $actor->id;
        $family->save();

        ActivityLogger::record('item_family.created', $family, "Created item family {$family->code}.", ['after' => $this->snapshot($family)]);

        return $family;
    }

    /**
     * Update the family. Category and removal strategy flow to every variant (item names and SKUs stay as created);
     * base unit and tracking only reach variants without stock moves (their lock timestamps are unset).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(User $actor, ItemFamily $family, array $data): ItemFamily
    {
        return DB::transaction(function () use ($actor, $family, $data): ItemFamily {
            $family = ItemFamily::query()->whereKey($family->id)->lockForUpdate()->firstOrFail();
            $before = $this->snapshot($family);
            $family->fill($data);
            $family->updated_by = $actor->id;
            $family->save();
            $after = $this->snapshot($family);

            if ($before === $after) {
                return $family;
            }

            $variants = Item::query()->where('family_id', $family->id)->lockForUpdate()->get();

            foreach ($variants as $item) {
                $item->category_id = $family->category_id;
                $item->removal_strategy = $family->removal_strategy;

                if ($item->base_uom_locked_at === null) {
                    $item->base_uom_id = $family->base_uom_id;
                }

                if ($item->costing_locked_at === null) {
                    $item->tracking = $family->tracking;
                }

                $item->updated_by = $actor->id;
                $item->save();
            }

            ActivityLogger::record('item_family.updated', $family, "Updated item family {$family->code}.", ['before' => $before, 'after' => $after]);

            return $family;
        }, attempts: 3);
    }

    public function addAttribute(User $actor, ItemFamily $family, string $name): ItemAttribute
    {
        return DB::transaction(function () use ($family, $name): ItemAttribute {
            $family = ItemFamily::query()->whereKey($family->id)->lockForUpdate()->firstOrFail();
            $attributes = ItemAttribute::query()->where('family_id', $family->id)->get();

            if ($attributes->count() >= self::MAX_ATTRIBUTES) {
                throw ValidationException::withMessages(['name' => 'A family can have at most '.self::MAX_ATTRIBUTES.' attributes.']);
            }

            if ($attributes->contains(fn (ItemAttribute $attribute): bool => mb_strtolower($attribute->name) === mb_strtolower($name))) {
                throw ValidationException::withMessages(['name' => 'This family already has that attribute.']);
            }

            $attribute = new ItemAttribute(['family_id' => $family->id, 'name' => $name, 'position' => (int) $attributes->max('position') + 1]);
            $attribute->save();
            ActivityLogger::record('item_family.attribute_added', $family, "Added attribute {$name} to {$family->code}.", ['after' => ['attribute' => $name]]);

            return $attribute;
        }, attempts: 3);
    }

    public function addValue(User $actor, ItemFamily $family, ItemAttribute $attribute, string $value, ?string $code = null): ItemAttributeValue
    {
        return DB::transaction(function () use ($family, $attribute, $value, $code): ItemAttributeValue {
            $attribute = ItemAttribute::query()->whereKey($attribute->id)->where('family_id', $family->id)->lockForUpdate()->firstOrFail();
            $values = ItemAttributeValue::query()->where('attribute_id', $attribute->id)->get();
            $code = $this->normaliseCode($code === null || $code === '' ? $value : $code);

            if ($code === '') {
                throw ValidationException::withMessages(['value' => 'The value needs at least one letter or digit for its SKU code.']);
            }

            if ($values->count() >= self::MAX_VALUES) {
                throw ValidationException::withMessages(['value' => 'An attribute can have at most '.self::MAX_VALUES.' values.']);
            }

            if ($values->contains(fn (ItemAttributeValue $existing): bool => mb_strtolower($existing->value) === mb_strtolower($value))) {
                throw ValidationException::withMessages(['value' => 'This attribute already has that value.']);
            }

            if ($values->contains(fn (ItemAttributeValue $existing): bool => $existing->code === $code)) {
                throw ValidationException::withMessages(['code' => "The SKU code {$code} is already used by another value of {$attribute->name}."]);
            }

            $row = new ItemAttributeValue(['attribute_id' => $attribute->id, 'value' => $value, 'code' => $code, 'position' => (int) $values->max('position') + 1]);
            $row->save();
            ActivityLogger::record('item_family.value_added', $family, "Added {$attribute->name} value {$value} to {$family->code}.", ['after' => ['attribute' => $attribute->name, 'value' => $value, 'code' => $code]]);

            return $row;
        }, attempts: 3);
    }

    /**
     * The attribute matrix: rows are the first attribute's values, columns every combination of the others.
     *
     * @return array{attributes: array<int, array{id: int, name: string, values: array<int, array{id: int, value: string, code: string}>}>, rows: array<int, array{id: int, label: string}>, columns: array<int, array{label: string}>, cells: array<int, array<int, array{ids: array<int, int>, exists: bool}>>}
     */
    public function matrix(ItemFamily $family): array
    {
        $attributes = $this->attributesWithValues($family);
        $existing = $this->existingSignatures($family, $attributes);
        $payload = ['attributes' => [], 'rows' => [], 'columns' => [], 'cells' => []];

        foreach ($attributes as $attribute) {
            $payload['attributes'][] = [
                'id' => $attribute->id,
                'name' => $attribute->name,
                'values' => $attribute->values->map(fn (ItemAttributeValue $value): array => ['id' => $value->id, 'value' => $value->value, 'code' => $value->code])->values()->all(),
            ];
        }

        if ($attributes->isEmpty() || $attributes->contains(fn (ItemAttribute $attribute): bool => $attribute->values->isEmpty())) {
            return $payload;
        }

        $rows = $attributes->first()->values;
        $columns = $this->product($attributes->slice(1)->values());

        foreach ($columns as $column) {
            $payload['columns'][] = ['label' => $column === [] ? 'Variant' : collect($column)->pluck('value')->implode(' / ')];
        }

        foreach ($rows as $row) {
            $payload['rows'][] = ['id' => $row->id, 'label' => $row->value];
            $payload['cells'][] = array_map(function (array $column) use ($row, $existing): array {
                $ids = [$row->id, ...array_map(fn (ItemAttributeValue $value): int => $value->id, $column)];

                return ['ids' => $ids, 'exists' => isset($existing[$this->signature($ids)])];
            }, $columns);
        }

        return $payload;
    }

    /**
     * Create the variants that do not exist yet. Each combination lists one value id per attribute.
     * Existing combinations are skipped, so repeating a request creates nothing twice.
     *
     * @param  list<list<int>>  $combinations
     * @return Collection<int, Item> the items created, in request order
     */
    public function createVariants(User $actor, ItemFamily $family, array $combinations): Collection
    {
        if (count($combinations) > self::MAX_PER_REQUEST) {
            throw ValidationException::withMessages(['combinations' => 'Create at most '.self::MAX_PER_REQUEST.' variants at a time.']);
        }

        return DB::transaction(function () use ($actor, $family, $combinations): Collection {
            $family = ItemFamily::query()->whereKey($family->id)->lockForUpdate()->firstOrFail();
            $attributes = $this->attributesWithValues($family);
            $existing = $this->existingSignatures($family, $attributes);
            $created = [];
            $seen = [];

            foreach ($combinations as $ids) {
                $values = $this->resolve($attributes, $ids);
                $signature = $this->signature(array_map(fn (ItemAttributeValue $value): int => $value->id, $values));

                if (isset($existing[$signature]) || isset($seen[$signature])) {
                    continue;
                }

                $seen[$signature] = true;
                $created[] = $this->createVariant($actor, $family, $values);
            }

            if ($created !== []) {
                ActivityLogger::record('item_family.variants_created', $family, 'Created '.count($created)." variant(s) of {$family->code}.", [
                    'after' => ['skus' => array_map(fn (Item $item): string => $item->sku, $created)],
                ]);
            }

            return collect($created);
        }, attempts: 3);
    }

    /**
     * SKU = family code + value codes in attribute order; a numeric suffix keeps it unique across the company's items.
     *
     * @param  list<ItemAttributeValue>  $values
     */
    public function skuFor(ItemFamily $family, array $values): string
    {
        $base = Str::limit(implode('-', [$family->code, ...array_map(fn (ItemAttributeValue $value): string => $value->code, $values)]), 56, '');
        $sku = $base;
        $suffix = 1;

        while (Item::query()->where('company_id', $family->company_id)->where('sku', $sku)->exists()) {
            $suffix++;
            $sku = $base.'-'.$suffix;
        }

        return $sku;
    }

    /**
     * @param  list<ItemAttributeValue>  $values
     */
    private function createVariant(User $actor, ItemFamily $family, array $values): Item
    {
        $item = new Item([
            'company_id' => $family->company_id,
            'family_id' => $family->id,
            'sku' => $this->skuFor($family, $values),
            'name' => trim($family->name.' '.implode(' ', array_map(fn (ItemAttributeValue $value): string => $value->value, $values))),
            'type' => 'stockable',
            'item_class' => $family->item_class,
            'category_id' => $family->category_id,
            'base_uom_id' => $family->base_uom_id,
            'tracking' => $family->tracking,
            'removal_strategy' => $family->removal_strategy,
            'costing_method' => InventorySetting::current()->default_costing_method,
            'is_purchasable' => true,
            'is_sellable' => true,
            'status' => 'active',
        ]);
        $item->created_by = $actor->id;
        $item->save();
        $item->attributeValues()->attach(array_map(fn (ItemAttributeValue $value): int => $value->id, $values));
        ActivityLogger::record('item.created', $item, "Created item {$item->sku} as a variant of {$family->code}.", [
            'after' => ['sku' => $item->sku, 'name' => $item->name, 'family' => $family->code],
        ]);

        return $item;
    }

    /**
     * One value of every attribute, in attribute order; rejects anything else.
     *
     * @param  Collection<int, ItemAttribute>  $attributes
     * @param  list<int>  $ids
     * @return list<ItemAttributeValue>
     */
    private function resolve(Collection $attributes, array $ids): array
    {
        $values = [];

        foreach ($attributes as $attribute) {
            $matches = $attribute->values->whereIn('id', $ids);

            if ($matches->count() !== 1) {
                throw ValidationException::withMessages(['combinations' => "Pick exactly one {$attribute->name} value for every variant."]);
            }

            $values[] = $matches->first();
        }

        if ($values === [] || count($ids) !== count($values)) {
            throw ValidationException::withMessages(['combinations' => 'Add attributes and values to the family before creating variants.']);
        }

        return $values;
    }

    /** @return Collection<int, ItemAttribute> */
    private function attributesWithValues(ItemFamily $family): Collection
    {
        return $family->itemAttributes()->with('values')->get();
    }

    /**
     * Signatures of the combinations that already exist. A variant made before an attribute was added carries only
     * some values (say Size, now that Colour exists): it stands in for the first combination it fits that no
     * complete variant covers, so adding an attribute never makes the matrix offer duplicates of existing variants.
     *
     * @param  Collection<int, ItemAttribute>  $attributes
     * @return array<string, true>
     */
    private function existingSignatures(ItemFamily $family, Collection $attributes): array
    {
        $current = $attributes->flatMap(fn (ItemAttribute $attribute): array => $attribute->values->pluck('id')->map(fn ($id): int => (int) $id)->all())->flip();
        $rows = DB::table('item_variant_values')
            ->join('items', 'items.id', '=', 'item_variant_values.item_id')
            ->where('items.family_id', $family->id)
            ->orderBy('item_variant_values.item_id')
            ->get(['item_variant_values.item_id', 'item_variant_values.attribute_value_id'])
            ->groupBy('item_id');
        $signatures = [];
        $partials = [];

        foreach ($rows as $group) {
            $ids = $group->pluck('attribute_value_id')->map(fn ($id): int => (int) $id)->filter(fn (int $id): bool => $current->has($id))->values()->all();

            if ($ids === []) {
                continue;
            }

            if (count($ids) >= $attributes->count()) {
                $signatures[$this->signature($ids)] = true;
            } else {
                $partials[] = $ids;
            }
        }

        $combinations = $attributes->reduce(fn (int $total, ItemAttribute $attribute): int => $total * max(1, $attribute->values->count()), 1);

        if ($partials === [] || $combinations > 20000) {
            return $signatures;
        }

        $all = $this->product($attributes);

        foreach ($partials as $ids) {
            foreach ($all as $combination) {
                $combinationIds = array_map(fn (ItemAttributeValue $value): int => $value->id, $combination);
                $signature = $this->signature($combinationIds);

                if (! isset($signatures[$signature]) && array_diff($ids, $combinationIds) === []) {
                    $signatures[$signature] = true;

                    break;
                }
            }
        }

        return $signatures;
    }

    /** @param  array<int, int>  $ids */
    private function signature(array $ids): string
    {
        sort($ids);

        return implode('-', $ids);
    }

    /**
     * Cartesian product of the attributes' values; one empty combination when there are no attributes.
     *
     * @param  Collection<int, ItemAttribute>  $attributes
     * @return list<list<ItemAttributeValue>>
     */
    private function product(Collection $attributes): array
    {
        $result = [[]];

        foreach ($attributes as $attribute) {
            $next = [];

            foreach ($result as $prefix) {
                foreach ($attribute->values as $value) {
                    $next[] = [...$prefix, $value];
                }
            }

            $result = $next;
        }

        return $result;
    }

    private function normaliseCode(string $text): string
    {
        return Str::upper(Str::limit((string) preg_replace('/[^A-Za-z0-9]+/', '', Str::ascii($text)), 20, ''));
    }

    /** @return array<string, mixed> */
    private function snapshot(ItemFamily $family): array
    {
        return [
            'code' => $family->code,
            'name' => $family->name,
            'item_class' => $family->item_class->value,
            'category_id' => $family->category_id,
            'base_uom_id' => $family->base_uom_id,
            'tracking' => $family->tracking->value,
            'removal_strategy' => $family->removal_strategy->value,
            'status' => $family->status->value,
        ];
    }
}
