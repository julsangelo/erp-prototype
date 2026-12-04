<?php

namespace App\Policies;

use App\Models\User;
use App\UserRole;
use App\UserStatus;

class UserPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->role === UserRole::Admin
            && $actor->status === UserStatus::Active
            && ! $actor->setup_pending;
    }

    public function view(User $actor, User $user): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $this->viewAny($actor);
    }

    public function update(User $actor, User $user): bool
    {
        return $this->viewAny($actor);
    }

    public function delete(User $actor, User $user): bool
    {
        return $this->viewAny($actor);
    }
}
