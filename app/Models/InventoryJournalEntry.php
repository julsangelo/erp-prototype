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
 * Append-only: amounts and accounts never change; a reversal posts mirrored rows. Only `status`
 * (pending → posted, for the GL module) may change on a single model.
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
 * @property string $amount
 * @property string|null $memo
 * @property JournalStatus $status
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read StockDocument|null $document
 */
class InventoryJournalEntry extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return (new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor()))
            ->allowUpdatesOf(['status', 'updated_at']);
    }

    protected static function booted(): void
    {
        static::updating(function (self $entry): void {
            if (array_diff(array_keys($entry->getDirty()), ['status', 'updated_at']) !== []) {
                throw new LogicException('Inventory journal entries cannot be changed. Post a reversal instead.');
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
        ];
    }
}
