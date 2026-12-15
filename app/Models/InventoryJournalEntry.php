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
 * Append-only: amounts and accounts never change; a reversal posts mirrored rows. Only the hand-off columns change:
 * `status` pending → posted (with gl_journal_id) or pending → exported (with export_batch_id, exported_at).
 * Posted and exported rows are final.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $stock_document_id
 * @property int|null $stock_move_id
 * @property int|null $production_order_id
 * @property string|null $source_type
 * @property int|null $source_id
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
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read StockDocument|null $document
 * @property-read ProductionOrder|null $productionOrder
 * @property-read StockMove|null $move
 */
class InventoryJournalEntry extends Model
{
    /** Columns the GL hand-off may set; everything else is immutable. */
    public const array HANDOFF_COLUMNS = ['status', 'updated_at', 'gl_journal_id', 'export_batch_id', 'exported_at'];

    protected $guarded = ['id'];

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    /** @return BelongsTo<StockMove, $this> */
    public function move(): BelongsTo
    {
        return $this->belongsTo(StockMove::class, 'stock_move_id');
    }

    /** @return BelongsTo<ProductionOrder, $this> */
    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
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
                throw new LogicException('Inventory journal entries cannot be changed. Post a reversal instead.');
            }

            $original = JournalStatus::tryFrom((string) $entry->getRawOriginal('status'));

            if ($original !== null && $original->isFinal()) {
                throw new LogicException('Posted or exported journal entries are final.');
            }
        });

        static::deleting(function (): never {
            throw new LogicException('Inventory journal entries cannot be deleted. Post a reversal instead.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'stock_document_id' => 'integer',
            'stock_move_id' => 'integer',
            'production_order_id' => 'integer',
            'source_id' => 'integer',
            'entry_date' => 'date',
            'amount' => 'decimal:4',
            'status' => JournalStatus::class,
            'gl_journal_id' => 'integer',
            'export_batch_id' => 'integer',
            'exported_at' => 'datetime',
        ];
    }
}
