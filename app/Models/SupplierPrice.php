<?php

namespace App\Models;

use App\Purchasing\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $supplier_id
 * @property int $item_id
 * @property string|null $supplier_sku
 * @property int $uom_id
 * @property string $min_qty
 * @property string $unit_price
 * @property string $currency
 * @property CarbonInterface $valid_from
 * @property CarbonInterface|null $valid_to
 * @property int|null $lead_time_days
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Supplier|null $supplier
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 */
#[Fillable([
    'item_id', 'supplier_sku', 'uom_id', 'min_qty', 'unit_price', 'currency',
    'valid_from', 'valid_to', 'lead_time_days',
])]
class SupplierPrice extends Model
{
    protected $attributes = [
        'status' => 'active',
        'min_qty' => '0',
        'currency' => 'PHP',
    ];

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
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

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'supplier_id' => 'integer',
            'item_id' => 'integer',
            'uom_id' => 'integer',
            'min_qty' => 'decimal:4',
            'unit_price' => 'decimal:6',
            'valid_from' => 'date',
            'valid_to' => 'date',
            'lead_time_days' => 'integer',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
