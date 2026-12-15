<?php

namespace App\Inventory\Enums;

/**
 * "Recost after back-dated postings" (Inventory settings). In RC-1 it only decides whether the Recost jobs menu
 * shows (it also shows while any job exists).
 */
enum RecostMode: string
{
    case Off = 'off';
    case Queue = 'queue';

    public function label(): string
    {
        return match ($this) {
            self::Off => 'Off',
            self::Queue => 'Queue for review',
        };
    }

    /**
     * Default by business profile: Queue for review in Manufacturing, Retail, Distribution and Food/Pharma, Off
     * for Services (a Purchasing profile; the Inventory profiles have no Services case).
     */
    public static function defaultFor(?string $profile): self
    {
        return $profile === 'services' ? self::Off : self::Queue;
    }
}
