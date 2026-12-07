<?php

namespace App\Inventory\Planning;

enum PlanningException: string
{
    case ReleaseNow = 'release_now';
    case Late = 'late';
    case Cancel = 'cancel';
    case Reschedule = 'reschedule';

    public function label(): string
    {
        return match ($this) {
            self::ReleaseNow => 'Release now',
            self::Late => 'Late',
            self::Cancel => 'Cancel',
            self::Reschedule => 'Reschedule',
        };
    }
}
