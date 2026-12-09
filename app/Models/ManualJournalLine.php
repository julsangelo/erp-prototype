<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a manual journal: an account with a debit or a credit (never both).
 *
 * @property int $id
 * @property int $manual_journal_id
 * @property int $line_no
 * @property int $gl_account_id
 * @property string $debit
 * @property string $credit
 * @property string|null $memo
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read GlAccount $account
 */
class ManualJournalLine extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'manual_journal_id' => 'integer',
            'line_no' => 'integer',
            'gl_account_id' => 'integer',
            'debit' => 'decimal:4',
            'credit' => 'decimal:4',
        ];
    }
}
