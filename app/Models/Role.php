<?php

namespace App\Models;

use App\Auth\PermissionSynchronizer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $key
 * @property string $name
 * @property string|null $description
 * @property bool $is_system
 * @property-read Collection<int, Permission> $permissions
 * @property-read Collection<int, User> $users
 */
#[Fillable(['key', 'name', 'description', 'is_system'])]
class Role extends Model
{
    public $timestamps = false;

    /**
     * Find a role by key, syncing the catalogue first if the role is missing.
     */
    public static function forKey(string $key): self
    {
        $role = self::query()->where('key', $key)->first();

        if ($role === null) {
            app(PermissionSynchronizer::class)->sync();
            $role = self::query()->where('key', $key)->firstOrFail();
        }

        return $role;
    }

    /**
     * IDs of every role that grants the permission.
     *
     * @return list<int>
     */
    public static function idsWithPermission(string $permissionKey): array
    {
        $ids = DB::table('permission_role')
            ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
            ->where('permissions.key', $permissionKey)
            ->orderBy('permission_role.role_id')
            ->pluck('permission_role.role_id')
            ->all();

        return array_values(array_map(intval(...), $ids));
    }

    /** @return BelongsToMany<Permission, $this> */
    public function permissions(): BelongsToMany
    {
        return $this->belongsToMany(Permission::class);
    }

    /** @return HasMany<User, $this> */
    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'is_system' => 'boolean',
        ];
    }
}
