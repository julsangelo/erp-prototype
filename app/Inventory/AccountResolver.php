<?php

namespace App\Inventory;

use App\Accounting\ChartResolver;
use App\Inventory\Enums\AccountRole;
use App\Models\Item;
use App\Models\ItemCategory;

/**
 * Resolves the GL account for an item and posting role: category → parent categories → company default.
 * Reads the chart of accounts mapping through ChartResolver (the public API is unchanged); a role with no account
 * throws "No account is mapped to <role>…".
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
        $resolved = app(ChartResolver::class)->resolve($role->value, $category);

        return [
            'code' => $resolved->code(),
            'source' => match ($resolved->source) {
                'category' => 'category',
                'parent' => 'parent',
                default => 'company',
            },
        ];
    }

    public function code(Item $item, AccountRole $role): string
    {
        return $this->for($item, $role)['code'];
    }
}
