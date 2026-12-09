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
 * queued for the general ledger. Append-only: only the hand-off columns change (pending → posted with
 * gl_journal_id, or pending → exported with export_batch_id); posted and exported rows are final. A correction
 * posts mirrored rows.
 *
 * @property int $id
 * @property int $company_id
 * @property string $source_type
 * @property int $source_id
 * @property CarbonInterface $entry_date
 * @property string $debit_account
 * @property string $credit_account
 * @property string $amount
 * @property string|null $memo
 * @property JournalStatus $status
 * @property int|null $gl_journal_id
 * @property int|null $export_batch_id
 * @property CarbonInterface|null $exported_at
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Model|null $source
 */
class PurchaseJournalEntry extends Model
{
    public const array HANDOFF_COLUMNS = ['status', 'updated_at', 'gl_journal_id', 'export_batch_id', 'exported_at'];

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
            ->allowUpdatesOf(self::HANDOFF_COLUMNS, ['status', JournalStatus::Pending->value]);
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            if (array_diff(array_keys($entry->getDirty()), self::HANDOFF_COLUMNS) !== []) {
                throw new LogicException('Purchase journal entries cannot be changed. Post a reversal instead.');
            }

            $original = JournalStatus::tryFrom((string) $entry->getRawOriginal('status'));

            if ($original !== null && $original->isFinal()) {
                throw new LogicException('Posted or exported journal entries are final.');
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
            'export_batch_id' => 'integer',
            'exported_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }
}
