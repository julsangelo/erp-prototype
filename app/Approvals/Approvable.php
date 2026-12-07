<?php

namespace App\Approvals;

use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;

/**
 * A document that goes through the approval matrix (purchase request, purchase order,
 * return to vendor, adjustment, ...). Implementations are Eloquent models registered in
 * ApprovalRegistry so the inbox can load them from an approval step.
 */
interface Approvable
{
    public function approvalDocumentType(): ApprovalDocumentType;

    public function approvalDocumentId(): int;

    public function approvalRevision(): int;

    /**
     * VAT-inclusive total as a decimal string, or the NEW total for an amendment.
     */
    public function approvalAmount(): string;

    public function approvalDepartmentId(): ?int;

    public function approvalCreatorId(): int;

    /**
     * Short label for the inbox, e.g. "PUR-2026-0147 · Orient Tomato Exports".
     */
    public function approvalLabel(): string;

    public function approvalUrl(): string;

    /**
     * Called inside the approval transaction once the last step is approved.
     */
    public function onFullyApproved(User $approver): void;

    /**
     * Called inside the approval transaction when any step is rejected.
     */
    public function onRejected(User $approver, string $comment): void;
}
