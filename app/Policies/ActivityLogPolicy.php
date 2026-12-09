<?php

namespace App\Policies;

use App\Models\User;

/**
 * The activity log is read-only: there are deliberately no create, update or delete abilities.
 */
class ActivityLogPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->canAny(['inventory.audit.view', 'hr.audit.view', 'hr.payroll.audit.view']);
    }
}
