<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property int $uom_id
 * @property string $factor_to_base
 * @property bool $is_purchase
 * @property bool $is_sales
 * @property string|null $barcode
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 */
#[Fillable(['company_id', 'item_id', 'uom_id', 'factor_to_base', 'is_purchase', 'is_sales', 'barcode'])]
class ItemUomConversion extends Model
{
    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'uom_id' => 'integer',
            'factor_to_base' => 'decimal:8',
            'is_purchase' => 'boolean',
            'is_sales' => 'boolean',
        ];
    }
}
