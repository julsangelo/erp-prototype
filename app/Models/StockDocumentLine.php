<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * @property int $id
 * @property int $document_id
 * @property int $line_no
 * @property int $item_id
 * @property string $qty
 * @property int $uom_id
 * @property string $qty_base
 * @property int|null $from_location_id
 * @property int|null $to_location_id
 * @property int|null $lot_id
 * @property string|null $lot_no
 * @property CarbonInterface|null $expiry_date
 * @property string|null $serial_no
 * @property string|null $unit_cost
 * @property string|null $notes
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read StockDocument|null $document
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 * @property-read Location|null $fromLocation
 * @property-read Location|null $toLocation
 * @property-read Lot|null $lot
 */
#[Fillable([
    'line_no', 'item_id', 'qty', 'uom_id', 'qty_base', 'from_location_id', 'to_location_id', 'lot_id', 'lot_no',
    'expiry_date', 'serial_no', 'unit_cost', 'notes',
])]
class StockDocumentLine extends Model
{
    protected static function booted(): void
    {
        $guard = function (self $line): void {
            $document = StockDocument::query()->find($line->document_id);

            if ($document !== null && $document->isLocked()) {
                throw new LogicException("Lines of {$document->number} cannot be changed once it is {$document->status->value}.");
            }
        };

        static::updating($guard);
        static::deleting($guard);
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'document_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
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

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'document_id' => 'integer',
            'line_no' => 'integer',
            'item_id' => 'integer',
            'qty' => 'decimal:4',
            'uom_id' => 'integer',
            'qty_base' => 'decimal:4',
            'from_location_id' => 'integer',
            'to_location_id' => 'integer',
            'lot_id' => 'integer',
            'expiry_date' => 'date',
            'unit_cost' => 'decimal:6',
        ];
    }
}
