<?php

namespace App\Approvals;

/**
 * An approvable document that knows who asked for it, for "Head of requesting department" steps.
 * Documents without it use their first blocked user (see Approvable::approvalBlockedUserIds()).
 */
interface HasApprovalRequester
{
    public function approvalRequesterId(): ?int;
}
