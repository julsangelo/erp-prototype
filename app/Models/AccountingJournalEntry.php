<?php

namespace App\Models;

use App\Inventory\Enums\JournalStatus;
use App\Support\AppendOnlyQueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Journal lines of the accounting modules (payables, assets, manual and opening journals), written only through
 * App\Accounting\AccountingJournal::record(). One debit account, one credit account, one amount, a free-string
 * source link (e.g. 'payment_voucher', 12). Append-only like the other pair tables: only the hand-off columns
 * change, pending → posted (gl_journal_id) or pending → exported (export_batch_id); posted and exported are final.
 *
 * @property int $id
 * @property int $company_id
 * @property string $source_type
 * @property int $source_id
 * @property int|null $posting_request_id
 * @property CarbonInterface $entry_date
 * @property string $debit_account
 * @property string $credit_account
 * @property int|null $debit_account_id
 * @property int|null $credit_account_id
 * @property string $amount
 * @property string|null $memo
 * @property JournalStatus $status
 * @property int|null $gl_journal_id
 * @property int|null $export_batch_id
 * @property CarbonInterface|null $exported_at
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read GlAccount|null $debitAccount
 * @property-read GlAccount|null $creditAccount
 */
class AccountingJournalEntry extends Model
{
    public const array HANDOFF_COLUMNS = ['status', 'updated_at', 'gl_journal_id', 'export_batch_id', 'exported_at'];

    protected $guarded = ['id'];

    /** @return BelongsTo<GlAccount, $this> */
    public function debitAccount(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'debit_account_id');
    }

    /** @return BelongsTo<GlAccount, $this> */
    public function creditAccount(): BelongsTo
    {
        return $this->belongsTo(GlAccount::class, 'credit_account_id');
    }

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return (new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()))
            ->allowUpdatesOf(self::HANDOFF_COLUMNS, ['status', JournalStatus::Pending->value]);
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            if (array_diff(array_keys($entry->getDirty()), self::HANDOFF_COLUMNS) !== []) {
                throw new LogicException('Accounting journal entries cannot be changed. Post a reversal instead.');
            }

            $original = JournalStatus::tryFrom((string) $entry->getRawOriginal('status'));

            if ($original !== null && $original->isFinal()) {
                throw new LogicException('Posted or exported journal entries are final.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Accounting journal entries cannot be deleted. Post a reversal instead.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'source_id' => 'integer',
            'posting_request_id' => 'integer',
            'entry_date' => 'date',
            'debit_account_id' => 'integer',
            'credit_account_id' => 'integer',
            'amount' => 'decimal:4',
            'status' => JournalStatus::class,
            'gl_journal_id' => 'integer',
            'export_batch_id' => 'integer',
            'exported_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }
}
