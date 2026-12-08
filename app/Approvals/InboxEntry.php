<?php

namespace App\Approvals;

use App\Models\ApprovalStep;

final readonly class InboxEntry
{
    public function __construct(
        public ApprovalStep $step,
        public Approvable $document,
    ) {}
}
