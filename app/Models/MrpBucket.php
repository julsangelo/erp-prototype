<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One week of one item's gross-to-net grid in a planning run.
 *
 * @property int $id
 * @property int $run_id
 * @property int $item_id
 * @property int $level
 * @property CarbonInterface $week_start
 * @property string $gross
 * @property string $scheduled_receipts
 * @property string $projected_on_hand
 * @property string $net
 * @property string $planned_receipt
 * @property string $planned_release
 * @property-read Item|null $item
 */
class MrpBucket extends Model
{
    public $timestamps = false;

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
            'run_id' => 'integer',
            'item_id' => 'integer',
            'level' => 'integer',
            'week_start' => 'date',
            'gross' => 'decimal:4',
            'scheduled_receipts' => 'decimal:4',
            'projected_on_hand' => 'decimal:4',
            'net' => 'decimal:4',
            'planned_receipt' => 'decimal:4',
            'planned_release' => 'decimal:4',
        ];
    }
}
