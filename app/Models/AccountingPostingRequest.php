<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One AccountingJournal::record() call, keyed by its idempotency key (unique per company): a repeat with the same
 * key returns the entries of the first call instead of writing them again.
 *
 * @property int $id
 * @property int $company_id
 * @property string $idempotency_key
 * @property string $source_type
 * @property int $source_id
 * @property int|null $user_id
 * @property CarbonInterface|null $created_at
 */
class AccountingPostingRequest extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return HasMany<AccountingJournalEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(AccountingJournalEntry::class, 'posting_request_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'source_id' => 'integer',
            'user_id' => 'integer',
        ];
    }
}
