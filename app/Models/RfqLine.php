<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $rfq_id
 * @property int $item_id
 * @property string|null $description
 * @property string $qty
 * @property int $uom_id
 * @property int|null $request_line_id
 * @property-read Rfq|null $rfq
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 */
class RfqLine extends Model
{
    /** @return BelongsTo<Rfq, $this> */
    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class);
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rfq_id' => 'integer',
            'item_id' => 'integer',
            'qty' => 'decimal:4',
            'uom_id' => 'integer',
            'request_line_id' => 'integer',
        ];
    }
}
