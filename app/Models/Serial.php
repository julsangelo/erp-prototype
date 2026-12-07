<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property string $serial_no
 * @property int|null $lot_id
 * @property string $status in_stock|out
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Lot|null $lot
 */
#[Fillable(['company_id', 'item_id', 'serial_no', 'lot_id', 'status'])]
class Serial extends Model
{
    public const string IN_STOCK = 'in_stock';

    public const string OUT = 'out';

    protected $attributes = [
        'status' => self::IN_STOCK,
    ];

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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'lot_id' => 'integer',
        ];
    }
}
