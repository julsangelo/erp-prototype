<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Booked hours of one work center on a production order. applied_* = what is already journaled to WIP.
 *
 * @property int $id
 * @property int $production_order_id
 * @property int $seq
 * @property int $work_center_id
 * @property string $planned_hours
 * @property string $actual_hours
 * @property string $applied_hours
 * @property string $applied_labour
 * @property string $applied_overhead
 * @property-read WorkCenter|null $workCenter
 * @property-read ProductionOrder|null $order
 */
class ProductionOrderOperation extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<WorkCenter, $this> */
    public function workCenter(): BelongsTo
    {
        return $this->belongsTo(WorkCenter::class);
    }

    /** @return BelongsTo<ProductionOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'production_order_id' => 'integer',
            'seq' => 'integer',
            'work_center_id' => 'integer',
            'planned_hours' => 'decimal:4',
            'actual_hours' => 'decimal:4',
            'applied_hours' => 'decimal:4',
            'applied_labour' => 'decimal:4',
            'applied_overhead' => 'decimal:4',
        ];
    }
}
