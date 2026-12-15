<?php

namespace App\Approvals;

use App\Models\Role;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;
use App\UserStatus;

/**
 * People who can approve something: candidates for department head and deputy, and for
 * named-user approval steps.
 */
class ApproverDirectory
{
    /**
     * Every approve permission: the approve key of each approval document type, plus stock counts.
     *
     * @return list<string>
     */
    public static function approveKeys(): array
    {
        $keys = array_map(fn (ApprovalDocumentType $type): string => $type->approvePermission(), ApprovalDocumentType::cases());
        $keys[] = 'inventory.counts.approve';

        return array_values(array_unique($keys));
    }

    /**
     * The approve permissions a department head or deputy needs one of: only the purchase request and
     * purchase order matrices have "Head of requesting department" steps.
     *
     * @return list<string>
     */
    public static function headKeys(): array
    {
        return array_values(array_unique(array_map(
            fn (ApprovalDocumentType $type): string => $type->approvePermission(),
            ApprovalDocumentType::matrixTypes(),
        )));
    }

    public static function canHeadDepartment(User $user): bool
    {
        foreach (self::headKeys() as $key) {
            if ($user->hasPermission($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Active, set-up users holding at least one of the given approve permissions (default: any), with the
     * approve keys they hold.
     *
     * @param  list<string>|null  $keys
     * @return list<array{id: int, name: string, approves: list<string>}>
     */
    public static function approvers(?array $keys = null): array
    {
        $rolesByKey = [];

        foreach ($keys ?? self::approveKeys() as $key) {
            foreach (Role::idsWithPermission($key) as $roleId) {
                $rolesByKey[$roleId][] = $key;
            }
        }

        if ($rolesByKey === []) {
            return [];
        }

        return array_values(User::query()
            ->where('status', UserStatus::Active)
            ->where('setup_pending', false)
            ->whereIn('role_id', array_keys($rolesByKey))
            ->orderBy('name')
            ->get(['id', 'name', 'role_id'])
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name, 'approves' => $rolesByKey[$user->role_id] ?? []])
            ->all());
    }
}
