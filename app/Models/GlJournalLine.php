<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Immutable debit or credit line in a posted general-ledger journal.
 *
 * @property int $id
 * @property int $company_id
 * @property int $journal_id
 * @property int $account_id
 * @property CarbonInterface $entry_date
 * @property string $debit
 * @property string $credit
 * @property string|null $memo
 * @property string|null $source_line_type
 * @property int|null $source_line_id
 * @property-read GlJournal $journal
 * @property-read GlAccount $account
 */
class GlJournalLine extends Model
{
    protected $guarded = ['id'];

    protected static function booted(): void
    {
        static::updating(fn (): never => throw new LogicException('General-ledger lines are immutable; post a correcting journal instead.'));
        static::deleting(fn (): never => throw new LogicException('General-ledger lines are immutable; post a correcting journal instead.'));
    }

    /** @return BelongsTo<GlJournal, $this> */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(GlJournal::class, 'journal_id');
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'account_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'journal_id' => 'integer',
            'account_id' => 'integer',
            'entry_date' => 'date',
            'debit' => 'decimal:4',
            'credit' => 'decimal:4',
            'source_line_id' => 'integer',
        ];
    }
}
