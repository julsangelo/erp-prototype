<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $stock_count_id
 * @property int $item_id
 * @property int $location_id
 * @property int|null $lot_id
 * @property string $expected_qty Frozen at the snapshot; never recalculated.
 * @property string|null $counted_qty
 * @property string|null $variance_qty counted − expected, stored on save.
 * @property string $unit_cost_snapshot
 * @property int|null $reason_code_id
 * @property int|null $counted_by
 * @property CarbonInterface|null $counted_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read StockCount|null $count
 * @property-read Item|null $item
 * @property-read Location|null $location
 * @property-read Lot|null $lot
 * @property-read ReasonCode|null $reasonCode
 */
#[Fillable(['item_id', 'location_id', 'lot_id', 'expected_qty', 'unit_cost_snapshot'])]
class StockCountLine extends Model
{
    /** @return BelongsTo<StockCount, $this> */
    public function count(): BelongsTo
    {
        return $this->belongsTo(StockCount::class, 'stock_count_id');
    }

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

    /** @return BelongsTo<ReasonCode, $this> */
    public function reasonCode(): BelongsTo
    {
        return $this->belongsTo(ReasonCode::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'stock_count_id' => 'integer',
            'item_id' => 'integer',
            'location_id' => 'integer',
            'lot_id' => 'integer',
            'expected_qty' => 'decimal:4',
            'counted_qty' => 'decimal:4',
            'variance_qty' => 'decimal:4',
            'unit_cost_snapshot' => 'decimal:6',
            'reason_code_id' => 'integer',
            'counted_by' => 'integer',
            'counted_at' => 'datetime',
        ];
    }
}
