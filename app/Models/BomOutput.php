<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * By-product of a BOM, received at net realisable value (cost_share_nrv per base unit).
 *
 * @property int $id
 * @property int $bom_id
 * @property int $item_id
 * @property string $qty
 * @property int $uom_id
 * @property string $qty_base
 * @property string $cost_share_nrv
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 */
class BomOutput extends Model
{
    protected $guarded = ['id'];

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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bom_id' => 'integer',
            'item_id' => 'integer',
            'qty' => 'decimal:4',
            'uom_id' => 'integer',
            'qty_base' => 'decimal:4',
            'cost_share_nrv' => 'decimal:6',
        ];
    }
}
