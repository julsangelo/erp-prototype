<?php

namespace App\Approvals;

/**
 * Who an approval step targets. Role steps work as before (anyone with the role); head and
 * named-user steps are resolved to one person at submit, or fall back to the rule's fallback role.
 */
enum ApproverType: string
{
    case Role = 'role';
    case DepartmentHead = 'head_of_department';
    case User = 'user';

    public function label(): string
    {
        return match ($this) {
            self::Role => 'Role',
            self::DepartmentHead => 'Head of requesting department',
            self::User => 'Named user',
        };
    }

    /** Head and named-user targets need a fallback role. */
    public function needsFallback(): bool
    {
        return $this !== self::Role;
    }
}
