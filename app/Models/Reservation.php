<?php

namespace App\Models;

use App\Manufacturing\Enums\ReservationStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Stock set aside for a source document (e.g. a production order). Mirrors stock_balances.qty_reserved;
 * written only by ReservationService and consumed by PostingService. Not a stock move.
 *
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property int $location_id
 * @property int|null $lot_id
 * @property int $lot_key
 * @property string $qty
 * @property string $source_type
 * @property int $source_id
 * @property ReservationStatus $status
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Location|null $location
 * @property-read Lot|null $lot
 */
class Reservation extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'open'];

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

    /** @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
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
            'qty' => 'decimal:4',
            'source_id' => 'integer',
            'status' => ReservationStatus::class,
        ];
    }
}
