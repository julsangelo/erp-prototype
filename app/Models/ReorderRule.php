<?php

namespace App\Models;

use App\Inventory\Enums\ReplenishBy;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property int $warehouse_id
 * @property string $min_qty
 * @property string $max_qty
 * @property string $multiple
 * @property string $safety_stock
 * @property ReplenishBy $replenish_by
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Warehouse|null $warehouse
 */
#[Fillable(['company_id', 'item_id', 'warehouse_id', 'min_qty', 'max_qty', 'multiple', 'safety_stock', 'replenish_by'])]
class ReorderRule extends Model
{
    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'warehouse_id' => 'integer',
            'min_qty' => 'decimal:4',
            'max_qty' => 'decimal:4',
            'multiple' => 'decimal:4',
            'safety_stock' => 'decimal:4',
            'replenish_by' => ReplenishBy::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
