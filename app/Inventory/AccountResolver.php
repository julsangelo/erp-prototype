<?php

namespace App\Inventory;

use App\Inventory\Enums\AccountRole;
use App\Models\InventorySetting;
use App\Models\Item;
use App\Models\ItemCategory;

/**
 * Resolves the GL account for an item and posting role: category → parent categories → company default.
 */
class AccountResolver
{
    /** @return array{code: string, source: 'category'|'parent'|'company'} */
    public function for(Item $item, AccountRole|string $role): array
    {
        $role = $role instanceof AccountRole ? $role : AccountRole::from($role);
        $category = $item->category_id === null ? null : ($item->category ?? ItemCategory::query()->find($item->category_id));

        return $this->forCategory($category, $role);
    }

    /** @return array{code: string, source: 'category'|'parent'|'company'} */
    public function forCategory(?ItemCategory $category, AccountRole $role): array
    {
        $column = $role->categoryColumn();
        $source = 'category';
        $seen = [];

        while ($column !== null && $category !== null && ! in_array($category->id, $seen, true)) {
            $code = $category->getAttribute($column);

            if (is_string($code) && $code !== '') {
                return ['code' => $code, 'source' => $source];
            }

            $seen[] = $category->id;
            $source = 'parent';
            $category = $category->parent_id === null ? null : ItemCategory::query()->find($category->parent_id);
        }

        return ['code' => InventorySetting::current()->defaultAccounts()[$role->value], 'source' => 'company'];
    }

    public function code(Item $item, AccountRole $role): string
    {
        return $this->for($item, $role)['code'];
    }
}
