<?php

namespace App\Models;

use App\Support\AppendOnlyQueryBuilder;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use LogicException;

/**
 * Append-only ledger row: one per document line and leg. Never updated or deleted.
 *
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property int|null $lot_id
 * @property int|null $serial_id
 * @property int $from_location_id
 * @property int $to_location_id
 * @property string $qty_base
 * @property string $unit_cost
 * @property string $total_cost
 * @property CarbonInterface $posted_at
 * @property int $document_id
 * @property int|null $document_line_id
 * @property int|null $reversal_of_id
 * @property int|null $created_by
 * @property CarbonInterface|null $created_at
 * @property-read Item|null $item
 * @property-read Lot|null $lot
 * @property-read Serial|null $serial
 * @property-read Location|null $fromLocation
 * @property-read Location|null $toLocation
 * @property-read StockDocument|null $document
 * @property-read StockDocumentLine|null $line
 * @property-read User|null $creator
 */
class StockMove extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<Serial, $this> */
    public function serial(): BelongsTo
    {
        return $this->belongsTo(Serial::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'document_id');
    }

    /** @return BelongsTo<StockDocumentLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(StockDocumentLine::class, 'document_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** Mass updates and deletes through the query builder are refused too (model events do not fire for them). */
    protected function newBaseQueryBuilder(): Builder
    {
        $connection = $this->getConnection();

        return new AppendOnlyQueryBuilder($connection, $connection->getQueryGrammar(), $connection->getPostProcessor());
    }

    protected static function booted(): void
    {
        static::updating(function (): never {
            throw new LogicException('Stock moves cannot be changed. Post a reversal instead.');
        });

        static::deleting(function (): never {
            throw new LogicException('Stock moves cannot be deleted. Post a reversal instead.');
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'lot_id' => 'integer',
            'serial_id' => 'integer',
            'from_location_id' => 'integer',
            'to_location_id' => 'integer',
            'qty_base' => 'decimal:4',
            'unit_cost' => 'decimal:6',
            'total_cost' => 'decimal:4',
            'posted_at' => 'date',
            'document_id' => 'integer',
            'document_line_id' => 'integer',
            'reversal_of_id' => 'integer',
            'created_by' => 'integer',
        ];
    }
}
