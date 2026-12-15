<?php

namespace App\Models;

use App\Auth\PermissionCatalogue;
use App\UserStatus;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string $password
 * @property int $role_id
 * @property int|null $department_id
 * @property UserStatus $status
 * @property bool $setup_pending
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Role|null $role
 * @property-read Department|null $department
 */
#[Fillable(['name', 'email', 'password', 'role_id', 'status'])]
#[Hidden(['password', 'remember_token', 'setup_pending'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $attributes = [
        'status' => UserStatus::Active->value,
        'setup_pending' => false,
    ];

    /** @var array{role_id: int, keys: list<string>}|null */
    private ?array $permissionKeyCache = null;

    /** @return BelongsTo<Role, $this> */
    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function hasPermission(string $key): bool
    {
        return in_array($key, $this->permissionKeys(), true);
    }

    /**
     * Permission keys granted by the user's role. Inactive and set-up-pending accounts have none.
     *
     * @return list<string>
     */
    public function permissionKeys(): array
    {
        if ($this->status !== UserStatus::Active || $this->setup_pending || ! isset($this->attributes['role_id'])) {
            return [];
        }

        $roleId = $this->role_id;

        if ($this->permissionKeyCache === null || $this->permissionKeyCache['role_id'] !== $roleId) {
            $grants = DB::table('permissions')
                ->join('permission_role', 'permission_role.permission_id', '=', 'permissions.id')
                ->where('permission_role.role_id', $roleId)
                ->get(['permissions.key', 'permissions.group']);

            $keys = $grants->flatMap(function (object $grant): array {
                if (! isset(PermissionCatalogue::LEGACY_HR_GRANTS[$grant->key])) {
                    return [$grant->key];
                }

                return $grant->group === PermissionCatalogue::RETIRED_GROUP
                    ? []
                    : PermissionCatalogue::LEGACY_HR_GRANTS[$grant->key];
            })
                ->unique()->sort()->values()->all();

            $this->permissionKeyCache = [
                'role_id' => $roleId,
                'keys' => array_values(array_map(strval(...), $keys)),
            ];
        }

        return $this->permissionKeyCache['keys'];
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'role_id' => 'integer',
            'department_id' => 'integer',
            'status' => UserStatus::class,
            'setup_pending' => 'boolean',
        ];
    }
}
