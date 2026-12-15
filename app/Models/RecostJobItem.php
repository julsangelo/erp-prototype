<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An item of a recost job with its old (as posted) and new (replayed) average and stock value.
 * open_item_key = item_id while open, NULL once released (unique: one open job per item).
 *
 * @property int $id
 * @property int $job_id
 * @property int $item_id
 * @property CarbonInterface $from_date
 * @property string|null $qty_on_hand
 * @property string|null $old_average
 * @property string|null $new_average
 * @property string|null $old_value
 * @property string|null $new_value
 * @property int $moves_replayed
 * @property string|null $skip_reason
 * @property bool $open
 * @property int|null $open_item_key
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read RecostJob|null $job
 * @property-read Item|null $item
 */
class RecostJobItem extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<RecostJob, $this> */
    public function job(): BelongsTo
    {
        return $this->belongsTo(RecostJob::class, 'job_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'job_id' => 'integer',
            'item_id' => 'integer',
            'from_date' => 'date',
            'qty_on_hand' => 'decimal:4',
            'old_average' => 'decimal:6',
            'new_average' => 'decimal:6',
            'old_value' => 'decimal:4',
            'new_value' => 'decimal:4',
            'moves_replayed' => 'integer',
            'open' => 'boolean',
            'open_item_key' => 'integer',
        ];
    }
}
