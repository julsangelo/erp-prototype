<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One corrected outbound move of a recost job (the move itself is never edited), or the item's rounding
 * residual (stock_move_id null). difference = new − old total cost of the move; for a residual line it is the
 * stock value still to correct (positive: stock goes up).
 *
 * @property int $id
 * @property int $job_id
 * @property int $item_id
 * @property int|null $stock_move_id
 * @property CarbonInterface $move_date
 * @property string $qty
 * @property string $old_unit_cost
 * @property string $new_unit_cost
 * @property string $difference
 * @property string $debit_account
 * @property string $credit_account
 * @property CarbonInterface $entry_date
 * @property bool $frozen
 * @property int|null $production_order_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read RecostJob|null $job
 * @property-read Item|null $item
 * @property-read StockMove|null $stockMove
 * @property-read ProductionOrder|null $productionOrder
 */
class RecostJobLine extends Model
{
    protected $guarded = ['id'];

    public function isResidual(): bool
    {
        return $this->stock_move_id === null;
    }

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

    /** @return BelongsTo<StockMove, $this> */
    public function stockMove(): BelongsTo
    {
        return $this->belongsTo(StockMove::class);
    }

    /** @return BelongsTo<ProductionOrder, $this> */
    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'job_id' => 'integer',
            'item_id' => 'integer',
            'stock_move_id' => 'integer',
            'move_date' => 'date',
            'qty' => 'decimal:4',
            'old_unit_cost' => 'decimal:6',
            'new_unit_cost' => 'decimal:6',
            'difference' => 'decimal:4',
            'entry_date' => 'date',
            'frozen' => 'boolean',
            'production_order_id' => 'integer',
        ];
    }
}
