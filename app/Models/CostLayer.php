<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property int $stock_move_id
 * @property string $qty_remaining
 * @property string $unit_cost
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read StockMove|null $move
 */
class CostLayer extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<StockMove, $this> */
    public function move(): BelongsTo
    {
        return $this->belongsTo(StockMove::class, 'stock_move_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'stock_move_id' => 'integer',
            'qty_remaining' => 'decimal:4',
            'unit_cost' => 'decimal:6',
        ];
    }
}
