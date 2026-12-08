<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $bom_id
 * @property int $seq
 * @property int $work_center_id
 * @property string $hours_per_batch
 * @property-read WorkCenter|null $workCenter
 */
class BomOperation extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<WorkCenter, $this> */
    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'bom_id' => 'integer',
            'seq' => 'integer',
            'work_center_id' => 'integer',
            'hours_per_batch' => 'decimal:4',
        ];
    }
}
