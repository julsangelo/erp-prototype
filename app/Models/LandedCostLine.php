<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landed_cost_id
 * @property int $stock_document_line_id
 * @property string $basis_qty
 * @property string $basis_value
 * @property string|null $basis_weight
 * @property string|null $basis_volume
 * @property-read StockDocumentLine|null $receiptLine
 */
#[Fillable(['stock_document_line_id', 'basis_qty', 'basis_value', 'basis_weight', 'basis_volume'])]
class LandedCostLine extends Model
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
            'basis_qty' => 'decimal:4',
            'basis_value' => 'decimal:4',
            'basis_weight' => 'decimal:4',
            'basis_volume' => 'decimal:4',
        ];
    }
}
