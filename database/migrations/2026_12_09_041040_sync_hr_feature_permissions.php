<?php

use App\Auth\PermissionCatalogue;
use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            app(PermissionSynchronizer::class)->sync([
                'hr.positions.view', 'hr.positions.manage',
                ...array_merge(...array_values(PermissionCatalogue::LEGACY_HR_GRANTS)),
            ]);

            foreach (PermissionCatalogue::LEGACY_HR_GRANTS as $oldKey => $newKeys) {
                $legacy = DB::table('permissions')->where('key', $oldKey)
                    ->where('group', '!=', PermissionCatalogue::RETIRED_GROUP)
                    ->lockForUpdate()->first();

                if ($legacy === null) {
                    continue;
                }

                $newIds = DB::table('permissions')->whereIn('key', $newKeys)->pluck('id');
                DB::table('permission_role')->where('permission_id', $legacy->id)
                    ->orderBy('role_id')->chunkById(500, function ($grants) use ($newIds): void {
                        $rows = [];
                        foreach ($grants as $grant) {
                            foreach ($newIds as $permissionId) {
                                $rows[] = ['role_id' => $grant->role_id, 'permission_id' => $permissionId];
                            }
                        }
                        if ($rows !== []) {
                            DB::table('permission_role')->insertOrIgnore($rows);
                        }
                    }, 'role_id');

                DB::table('permissions')->where('id', $legacy->id)->update(['group' => PermissionCatalogue::RETIRED_GROUP]);
            }
        });
    }

    public function down(): void
    {
        // Keep grants and permission IDs through rollback.
    }
};
