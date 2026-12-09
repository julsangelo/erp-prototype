<?php

namespace App\Accounting;

use App\Models\GlAccount;

/**
 * The account a role resolved to and where it came from.
 */
final readonly class ResolvedAccount
{
    /**
     * @param  'reason'|'category'|'parent'|'warehouse'|'company'  $source
     * @param  int  $scopeId  id of the reason code, category (the one that defines it) or warehouse; 0 for company
     */
    public function __construct(
        public GlAccount $account,
        public string $source,
        public int $scopeId = 0,
    ) {}

    public function code(): string
    {
        return $this->account->code;
    }
}
