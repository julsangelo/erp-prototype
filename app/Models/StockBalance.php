<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Running balance per item, stock-holding location and lot (lot_key = lot_id ?? 0). Written only by PostingService.
 *
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property int $location_id
 * @property int|null $lot_id
 * @property int $lot_key
 * @property string $qty_on_hand
 * @property string $qty_reserved
 * @property string $value
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Location|null $location
 * @property-read Lot|null $lot
 */
class StockBalance extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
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
            'company_id' => 'integer',
            'item_id' => 'integer',
            'location_id' => 'integer',
            'lot_id' => 'integer',
            'lot_key' => 'integer',
            'qty_on_hand' => 'decimal:4',
            'qty_reserved' => 'decimal:4',
            'value' => 'decimal:4',
        ];
    }
}
