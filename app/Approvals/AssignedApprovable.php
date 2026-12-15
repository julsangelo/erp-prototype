<?php

namespace App\Approvals;

use App\Models\User;

/**
 * Uses one named reviewer per revision and records module-specific activity.
 */
interface AssignedApprovable extends Approvable
{
    public function permitsAssignedApprover(User $user): bool;
}
