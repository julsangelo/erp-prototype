<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landed_cost_id
 * @property int $stock_document_line_id
 * @property string $amount
 * @property string $on_hand_share
 * @property string $consumed_share
 * @property string $to_wip
 * @property string $to_cogs
 * @property string $to_other
 * @property string|null $old_unit_cost
 * @property string|null $new_unit_cost
 * @property-read StockDocumentLine|null $receiptLine
 */
class LandedCostAllocation extends Model
{
    /** @return BelongsTo<StockDocumentLine, $this> */
    public function receiptLine(): BelongsTo
    {
        return $this->belongsTo(StockDocumentLine::class, 'stock_document_line_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'landed_cost_id' => 'integer',
            'stock_document_line_id' => 'integer',
            'amount' => 'decimal:4',
            'on_hand_share' => 'decimal:4',
            'consumed_share' => 'decimal:4',
            'to_wip' => 'decimal:4',
            'to_cogs' => 'decimal:4',
            'to_other' => 'decimal:4',
            'old_unit_cost' => 'decimal:6',
            'new_unit_cost' => 'decimal:6',
        ];
    }
}
