<?php

namespace App\Models;

use App\Manufacturing\Enums\Consumption;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Material requirement of a production order, copied from the BOM at release (quantities in base units).
 *
 * @property int $id
 * @property int $production_order_id
 * @property int $line_no
 * @property int $item_id
 * @property Consumption $consumption
 * @property string $qty_per_unit
 * @property string $required_qty
 * @property string $reserved_qty
 * @property string $issued_qty
 * @property string $returned_qty
 * @property string $backflushed_qty
 * @property string $issued_value
 * @property string $returned_value
 * @property string $backflushed_value
 * @property int|null $child_order_id
 * @property-read Item|null $item
 * @property-read ProductionOrder|null $childOrder
 */
class ProductionOrderMaterial extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<ProductionOrder, $this> */
    public function childOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'child_order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'production_order_id' => 'integer',
            'line_no' => 'integer',
            'item_id' => 'integer',
            'consumption' => Consumption::class,
            'qty_per_unit' => 'decimal:8',
            'required_qty' => 'decimal:4',
            'reserved_qty' => 'decimal:4',
            'issued_qty' => 'decimal:4',
            'returned_qty' => 'decimal:4',
            'backflushed_qty' => 'decimal:4',
            'issued_value' => 'decimal:4',
            'returned_value' => 'decimal:4',
            'backflushed_value' => 'decimal:4',
            'child_order_id' => 'integer',
        ];
    }
}
