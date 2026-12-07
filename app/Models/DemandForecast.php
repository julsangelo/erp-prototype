<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Forecast demand for one item in one week (Monday), in the item's base UoM. Edited on the Material planning page.
 *
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property CarbonInterface $week_start
 * @property string $qty
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 */
class DemandForecast extends Model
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
            'week_start' => 'date',
            'qty' => 'decimal:4',
            'updated_by' => 'integer',
        ];
    }
}
