<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Moving-average state of an item; row-locked while posting.
 *
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property string $qty_on_hand
 * @property string $total_value
 * @property string $average_cost
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 */
class ItemValuation extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'qty_on_hand' => 'decimal:4',
            'total_value' => 'decimal:4',
            'average_cost' => 'decimal:6',
        ];
    }
}
