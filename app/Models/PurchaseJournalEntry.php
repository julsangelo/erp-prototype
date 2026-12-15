<?php

namespace App\Models;

use App\Inventory\Enums\JournalStatus;
use App\Support\AppendOnlyQueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Purchasing-side journal lines (non-stock receipts, service acceptances, supplier invoices, debit memos),
 * queued for the general ledger. Append-only: only `status` may change; a correction posts mirrored rows.
 *
 * @property int $id
 * @property int $company_id
 * @property string $source_type
 * @property int $source_id
 * @property CarbonInterface $entry_date
 * @property string $debit_account
 * @property string $credit_account
 * @property int|null $debit_account_id
 * @property int|null $credit_account_id
 * @property string $amount
 * @property string|null $memo
 * @property JournalStatus $status
 * @property int|null $gl_journal_id
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Model|null $source
 */
class PurchaseJournalEntry extends Model
{
    protected $guarded = ['id'];

    /** @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return (new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()))
            ->allowUpdatesOf(['status', 'gl_journal_id', 'updated_at']);
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            if (array_diff(array_keys($entry->getDirty()), ['status', 'updated_at']) !== []) {
                throw new LogicException('Purchase journal entries cannot be changed. Post a reversal instead.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Purchase journal entries cannot be deleted. Post a reversal instead.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'source_id' => 'integer',
            'entry_date' => 'date',
            'amount' => 'decimal:4',
            'status' => JournalStatus::class,
            'gl_journal_id' => 'integer',
            'created_by' => 'integer',
        ];
    }
}
