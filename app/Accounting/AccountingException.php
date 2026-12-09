<?php

namespace App\Accounting;

use App\Inventory\Exceptions\InventoryException;
use Carbon\CarbonInterface;

/**
 * An accounting rule blocks the action (no account mapped, account not ready for posting). Shown as a validation
 * error like every inventory rule.
 */
class AccountingException extends InventoryException
{
    public static function unmapped(RoleDefinition $role): self
    {
        return new self($role->unmappedMessage());
    }

    public static function notReady(string $code, string $field = 'journals'): self
    {
        return new self("Account {$code} is not ready for posting (archived, header or needs review). Fix it in the chart of accounts first.", $field);
    }

    public static function booksClosed(CarbonInterface $until, string $field = 'posting_date'): self
    {
        return new self("The books are closed up to {$until->format('d M Y')}. Post in an open period.", $field);
    }
}
