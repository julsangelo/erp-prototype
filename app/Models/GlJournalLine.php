<?php

namespace App\Models;

use App\Support\AppendOnlyQueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * A posted general-ledger line: one debit or one credit on one account, written by Post to GL (one debit and one
 * credit line per journal entry). Feeds the general ledger and the trial balance. Never changed or deleted.
 *
 * @property int $id
 * @property int $company_id
 * @property int $gl_journal_id
 * @property int $gl_account_id
 * @property CarbonInterface $entry_date
 * @property string $debit
 * @property string $credit
 * @property string|null $memo
 * @property string $source_entry_type inventory, purchasing or accounting (the pair table)
 * @property int $source_entry_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read GlJournal $journal
 * @property-read GlAccount $account
 */
class GlJournalLine extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<GlJournal, $this> */
    public function journal(): BelongsTo
    {
        return $this->belongsTo(GlJournal::class, 'gl_journal_id');
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'gl_account_id');
    }

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('GL lines cannot be changed. Post a reversing journal instead.');
        });

        static::deleting(function (): never {
            throw new LogicException('GL lines cannot be deleted. Post a reversing journal instead.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'gl_journal_id' => 'integer',
            'gl_account_id' => 'integer',
            'entry_date' => 'date',
            'debit' => 'decimal:4',
            'credit' => 'decimal:4',
            'source_entry_id' => 'integer',
        ];
    }
}
