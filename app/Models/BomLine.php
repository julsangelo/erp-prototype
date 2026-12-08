<?php

namespace App\Models;

use App\Manufacturing\Enums\Consumption;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $bom_id
 * @property int $line_no
 * @property int $component_item_id
 * @property string $qty
 * @property int $uom_id
 * @property string $qty_base
 * @property string $scrap_pct
 * @property Consumption $consumption
 * @property bool $is_phantom
 * @property-read Item|null $component
 * @property-read Uom|null $uom
 */
class BomLine extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Item, $this> */
    public function component(): BelongsTo
    {
        return $this->belongsTo(Item::class, 'component_item_id');
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bom_id' => 'integer',
            'line_no' => 'integer',
            'component_item_id' => 'integer',
            'qty' => 'decimal:4',
            'uom_id' => 'integer',
            'qty_base' => 'decimal:4',
            'scrap_pct' => 'decimal:2',
            'consumption' => Consumption::class,
            'is_phantom' => 'boolean',
        ];
    }
}
