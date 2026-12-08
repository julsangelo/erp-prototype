<?php

namespace App\Inventory\Enums;

/**
 * LIFO is deliberately absent (not allowed under PAS 2).
 */
enum CostingMethod: string
{
    case MovingAverage = 'moving_average';
    case Fifo = 'fifo';
    case Standard = 'standard';

    public function label(): string
    {
        return match ($this) {
            self::MovingAverage => 'Moving average',
            self::Fifo => 'FIFO',
            self::Standard => 'Standard cost',
        };
    }

    public function isAvailable(): bool
    {
        return $this === self::MovingAverage;
    }

    /** Methods an item may use (Phase 4A: standard cost per item; the company default stays moving average). */
    public function isSelectableForItems(): bool
    {
        return $this === self::MovingAverage || $this === self::Standard;
    }

    /** @return list<self> */
    public static function forItems(): array
    {
        return array_values(array_filter(self::cases(), fn (self $method): bool => $method->isSelectableForItems()));
    }

    /** @return list<self> */
    public static function available(): array
    {
        return array_values(array_filter(self::cases(), fn (self $method): bool => $method->isAvailable()));
    }
}
