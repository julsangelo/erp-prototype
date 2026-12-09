<?php

namespace App\Inventory\Enums;

use App\Accounting\AccountRoles;

/**
 * GL account roles used by inventory postings. The accounts come from the chart of accounts mapping
 * (App\Accounting\AccountRoles is the registry); `freight` is an alias of `accrued_landed_cost`.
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

    /** Legacy column on item_categories that overrides this role, if any (kept in step with the mapping). */
    public function categoryColumn(): ?string
    {
        return AccountRoles::get($this->value)->categoryColumn;
    }

    /** Default code of the role in the registry (today's code). */
    public function defaultCode(): string
    {
        return AccountRoles::get($this->value)->defaultCode;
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
