<?php

namespace App\Auth;

use Illuminate\Support\Facades\DB;

/**
 * Upserts the permission catalogue and built-in roles. Additive and idempotent:
 * it never removes custom roles or permissions granted outside the catalogue.
 */
class PermissionSynchronizer
{
    /** @param list<string>|null $newPermissionKeys */
    public function sync(?array $newPermissionKeys = null): void
    {
        DB::transaction(function () use ($newPermissionKeys): void {
            $permissions = PermissionCatalogue::permissions();
            if ($newPermissionKeys !== null) {
                $existing = DB::table('permissions')->whereIn('key', $newPermissionKeys)->pluck('key')->all();
                $permissions = array_intersect_key($permissions, array_flip(array_diff($newPermissionKeys, $existing)));
            }
            $roles = PermissionCatalogue::roles();

            $permissionRows = [];
            foreach ($permissions as $key => $permission) {
                $permissionRows[] = ['key' => $key, 'label' => $permission['label'], 'group' => $permission['group']];
            }
            DB::table('permissions')->upsert($permissionRows, ['key'], ['label', 'group']);

            $roleRows = [];
            foreach ($roles as $key => $role) {
                $roleRows[] = ['key' => $key, 'name' => $role['name'], 'description' => $role['description'], 'is_system' => true];
            }
            if ($newPermissionKeys === null) {
                DB::table('roles')->upsert($roleRows, ['key'], ['name', 'description', 'is_system']);
            }

            $permissionIds = DB::table('permissions')->whereIn('key', array_keys($permissions))->pluck('id', 'key');
            $roleIds = DB::table('roles')->whereIn('key', array_keys($roles))->pluck('id', 'key');

            $grants = [];
            foreach ($roles as $roleKey => $role) {
                foreach (array_intersect($role['permissions'], array_keys($permissions)) as $permissionKey) {
                    $grants[] = ['role_id' => $roleIds[$roleKey], 'permission_id' => $permissionIds[$permissionKey]];
                }
            }
            DB::table('permission_role')->insertOrIgnore($grants);
        });
    }
}
