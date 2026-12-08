<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property int $request_id
 * @property int $line_no
 * @property int $item_id
 * @property string $qty
 * @property int $uom_id
 * @property CarbonInterface|null $needed_by
 * @property string|null $est_unit_cost
 * @property string|null $source_type
 * @property int|null $source_id
 * @property string|null $notes
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseRequest|null $request
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 * @property-read Collection<int, PurchaseOrderLine> $orderLines
 */
#[Fillable([
    'line_no', 'item_id', 'qty', 'uom_id', 'needed_by', 'est_unit_cost',
    'source_type', 'source_id', 'notes',
])]
class PurchaseRequestLine extends Model
{
    /** @return BelongsTo<PurchaseRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class, 'request_id');
    }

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

    /** @return HasMany<PurchaseOrderLine, $this> */
    public function orderLines(): HasMany
    {
        return $this->hasMany(PurchaseOrderLine::class, 'request_line_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'request_id' => 'integer',
            'line_no' => 'integer',
            'item_id' => 'integer',
            'qty' => 'decimal:4',
            'uom_id' => 'integer',
            'needed_by' => 'date',
            'est_unit_cost' => 'decimal:6',
            'source_id' => 'integer',
        ];
    }
}
