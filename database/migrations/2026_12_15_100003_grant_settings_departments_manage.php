<?php

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Departments moved from Purchasing settings to Settings > Departments under the new key
 * settings.departments.manage. Every role that could manage departments before (it held
 * purchasing.settings.manage, custom roles included) keeps that ability.
 */
return new class extends Migration
{
    public function up(): void
    {
        (new PermissionSynchronizer)->sync();

        $newKey = DB::table('permissions')->where('key', 'settings.departments.manage')->value('id');
        $oldKey = DB::table('permissions')->where('key', 'purchasing.settings.manage')->value('id');

        if ($newKey === null || $oldKey === null) {
            return;
        }

        $grants = DB::table('permission_role')
            ->where('permission_id', $oldKey)
            ->pluck('role_id')
            ->map(fn (mixed $roleId): array => ['role_id' => $roleId, 'permission_id' => $newKey])
            ->all();

        if ($grants !== []) {
            DB::table('permission_role')->insertOrIgnore($grants);
        }
    }

    public function down(): void
    {
        // Additive only: the key may already be granted on purpose, so nothing is removed.
    }
};
