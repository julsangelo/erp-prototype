<?php

namespace App\Purchasing\Enums;

/**
 * pending = a later step not reached yet, waiting = the current step.
 */
enum ApprovalStepStatus: string
{
    case Pending = 'pending';
    case Waiting = 'waiting';
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Skipped = 'skipped';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending',
            self::Waiting => 'Waiting',
            self::Approved => 'Approved',
            self::Rejected => 'Rejected',
            self::Skipped => 'Skipped',
        };
    }
}
