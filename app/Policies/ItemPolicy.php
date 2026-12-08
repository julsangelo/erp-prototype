<?php

namespace App\Policies;

use App\Models\Item;
use App\Models\User;

class ItemPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('inventory.items.view');
    }

    public function view(User $actor, Item $item): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('inventory.items.manage');
    }

    public function update(User $actor, Item $item): bool
    {
        return $this->create($actor);
    }

    public function archive(User $actor, Item $item): bool
    {
        return $this->create($actor);
    }
}
