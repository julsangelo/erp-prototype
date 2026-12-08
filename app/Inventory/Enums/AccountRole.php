<?php

namespace App\Inventory\Enums;

/**
 * GL account roles used by inventory postings. Codes stay strings until the GL module exists.
 */
enum AccountRole: string
{
    case Inventory = 'inventory';
    case Cogs = 'cogs';
    case Grni = 'grni';
    case Adjustment = 'adjustment';
    case Loss = 'loss';
    case Wip = 'wip';
    case OpeningBalance = 'opening_balance';
    case WriteDown = 'write_down';
    case Freight = 'freight';
    case Ppv = 'ppv';
    /** Drop-ship deliveries: goods the supplier delivered straight to our customer, not yet billed to the customer. */
    case DropshipClearing = 'dropship_clearing';

    /** Column on item_categories that overrides this role, if any. */
    public function categoryColumn(): ?string
    {
        return match ($this) {
            self::Inventory => 'inventory_account',
            self::Cogs => 'cogs_account',
            self::Grni => 'grni_account',
            self::Adjustment => 'adjustment_account',
            self::Loss => 'loss_account',
            self::Wip => 'wip_account',
            default => null,
        };
    }

    public function defaultCode(): string
    {
        return match ($this) {
            self::Inventory => '1150',
            self::Cogs => '5100',
            self::Grni => '2110',
            self::Adjustment => '5190',
            self::Loss => '5191',
            self::Wip => '1160',
            self::OpeningBalance => '3900',
            self::WriteDown => '5195',
            self::Freight => '2120',
            self::Ppv => '5180',
            self::DropshipClearing => '2115',
        };
    }

    /** @return array<string, string> */
    public static function defaults(): array
    {
        $defaults = [];

        foreach (self::cases() as $role) {
            $defaults[$role->value] = $role->defaultCode();
        }

        return $defaults;
    }
}
