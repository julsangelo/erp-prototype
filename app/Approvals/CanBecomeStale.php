<?php

namespace App\Approvals;

/**
 * An Approvable whose subject can change outside the approval engine (e.g. a goods receipt draft cancelled in
 * Inventory), leaving a waiting step nobody should act on. The inbox hides such documents; approving or
 * rejecting one cancels it instead.
 */
interface CanBecomeStale
{
    /** Whether the request no longer has anything to approve. */
    public function approvalIsStale(): bool;

    /** Called inside the engine's transaction to cancel the request; the engine skips its open steps. */
    public function onApprovalStale(): void;
}
