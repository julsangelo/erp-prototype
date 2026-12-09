<?php

namespace App\Http\Controllers;

use App\Auth\PermissionCatalogue;
use App\Http\Requests\UpdateRoleRequest;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\ActivityLogger;
use App\UserStatus;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    private const string MANAGE_USERS = 'users.manage';

    public function index(): Response
    {
        Gate::authorize('viewAny', Role::class);

        $roles = Role::query()->with('permissions:id,key')->withCount('users')->orderBy('id')->get();
        $payload = [];

        foreach ($roles as $role) {
            $payload[] = $this->roleDetails($role);
        }

        return Inertia::render('roles/index', [
            'roles' => $payload,
            'permissionGroups' => $this->permissionGroups(),
        ]);
    }

    public function edit(Role $role): Response
    {
        Gate::authorize('update', $role);

        $role->load('permissions:id,key')->loadCount('users');

        return Inertia::render('roles/edit', [
            'role' => $this->roleDetails($role),
            'permissionGroups' => $this->permissionGroups(),
        ]);
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        DB::transaction(function () use ($request, $role): void {
            $role = Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail();
            $before = $this->auditSnapshot($role);
            $permissionKeys = $request->permissionKeys();

            if (! in_array(self::MANAGE_USERS, $permissionKeys, true)) {
                $this->ensureUserManagerRemains($role);
            }

            $role->fill([
                'name' => $request->string('name')->trim()->value(),
                'description' => $request->description(),
            ]);
            $role->save();
            $role->permissions()->sync(
                Permission::query()->whereIn('key', $permissionKeys)->pluck('id')
                    ->merge($role->permissions()->whereIn('key', array_keys(PermissionCatalogue::LEGACY_HR_GRANTS))->pluck('permissions.id'))
                    ->all(),
            );

            $after = $this->auditSnapshot($role);

            if ($before !== $after) {
                ActivityLogger::record('role.updated', $role, "Updated role {$role->name}.", [
                    'before' => $before,
                    'after' => $after,
                ]);
            }
        }, attempts: 3);

        Inertia::flash('message', 'Role updated.');

        if ($request->user()?->fresh()?->hasPermission(self::MANAGE_USERS) !== true) {
            return to_route('home');
        }

        return to_route('roles.index');
    }

    /**
     * Refuse to drop users.manage from a role if no other active, set-up user would keep it.
     */
    private function ensureUserManagerRemains(Role $role): void
    {
        $managerRoles = Role::idsWithPermission(self::MANAGE_USERS);

        if (! in_array($role->id, $managerRoles, true)) {
            return;
        }

        $remainingManagers = User::query()
            ->whereIn('role_id', array_values(array_diff($managerRoles, [$role->id])))
            ->where('status', UserStatus::Active)
            ->where('setup_pending', false)
            ->lockForUpdate()
            ->count();

        if ($remainingManagers === 0) {
            throw ValidationException::withMessages([
                'permissions' => 'Keep at least one active user who can manage users and roles.',
            ]);
        }
    }

    /**
     * @return array{id: int, key: string, name: string, description: string|null, is_system: bool, users_count: int, permissions: list<string>}
     */
    private function roleDetails(Role $role): array
    {
        return [
            'id' => $role->id,
            'key' => $role->key,
            'name' => $role->name,
            'description' => $role->description,
            'is_system' => $role->is_system,
            'users_count' => (int) $role->getAttribute('users_count'),
            'permissions' => $this->permissionKeysOf($role),
        ];
    }

    /** @return list<string> */
    private function permissionKeysOf(Role $role): array
    {
        return array_values($role->permissions->sortBy('id')->pluck('key')->diff(array_keys(PermissionCatalogue::LEGACY_HR_GRANTS))->all());
    }

    /** @return array{name: string, description: string|null, permissions: list<string>} */
    private function auditSnapshot(Role $role): array
    {
        $keys = $role->permissions()->orderBy('permissions.key')->pluck('permissions.key')->all();

        return [
            'name' => $role->name,
            'description' => $role->description,
            'permissions' => array_values(array_map(strval(...), $keys)),
        ];
    }

    /**
     * Every permission grouped for display, in catalogue group order.
     *
     * @return list<array{group: string, label: string, permissions: list<array{key: string, label: string, description: string, is_new: bool}>}>
     */
    private function permissionGroups(): array
    {
        $labels = PermissionCatalogue::groups();
        $details = PermissionCatalogue::details();
        $grouped = [];

        foreach (Permission::query()->whereNotIn('key', array_keys(PermissionCatalogue::LEGACY_HR_GRANTS))->orderBy('id')->get() as $permission) {
            $grouped[$permission->group][] = [
                'key' => $permission->key,
                'label' => $permission->label,
                'description' => $details[$permission->key]['description'] ?? $permission->label,
                'is_new' => $details[$permission->key]['is_new'] ?? false,
            ];
        }

        $order = array_flip(array_keys($labels));
        uksort($grouped, fn (string $a, string $b): int => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));

        $groups = [];

        foreach ($grouped as $group => $permissions) {
            $groups[] = [
                'group' => $group,
                'label' => $labels[$group] ?? Str::headline($group),
                'permissions' => $permissions,
            ];
        }

        return $groups;
    }
}
