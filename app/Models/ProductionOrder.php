<?php

namespace App\Models;

use App\Manufacturing\Enums\ProductionOrderStatus;
use App\Manufacturing\Enums\ProductionOrderType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property ProductionOrderType $order_type
 * @property int|null $purchase_order_line_id Purchasing PO line of a subcontract order (no foreign key)
 * @property int|null $consume_location_id subcontractor location the components are sent to (subcontract orders)
 * @property int|null $parent_id
 * @property int $item_id
 * @property int $bom_id
 * @property array<string, mixed>|null $bom_snapshot
 * @property string $planned_qty
 * @property string $produced_qty
 * @property string $scrapped_qty
 * @property int $uom_id
 * @property int $source_location_id
 * @property int $output_location_id
 * @property int $wip_location_id
 * @property CarbonInterface $planned_date
 * @property ProductionOrderStatus $status
 * @property CarbonInterface|null $released_at
 * @property CarbonInterface|null $closed_at
 * @property string $material_cost
 * @property string $labour_cost
 * @property string $overhead_cost
 * @property string $external_cost subcontract fees charged to the order while open
 * @property string $output_value
 * @property string $abnormal_scrap_value
 * @property string $variance
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $closed_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Bom|null $bom
 * @property-read Uom|null $uom
 * @property-read ProductionOrder|null $parent
 * @property-read Location|null $sourceLocation
 * @property-read Location|null $outputLocation
 * @property-read Location|null $consumeLocation
 * @property-read User|null $creator
 * @property-read Collection<int, ProductionOrder> $children
 * @property-read Collection<int, ProductionOrderMaterial> $materials
 * @property-read Collection<int, ProductionOrderOperation> $operations
 * @property-read Collection<int, ProductionOutput> $outputs
 * @property-read Collection<int, ProductionOrderVariance> $variances
 */
class ProductionOrder extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'draft', 'order_type' => 'in_house'];

    public function isSubcontract(): bool
    {
        return $this->order_type === ProductionOrderType::Subcontract;
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Bom, $this> */
    public function bom(): BelongsTo
    {
        return $this->belongsTo(Bom::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return BelongsTo<ProductionOrder, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'parent_id');
    }

    /** @return HasMany<ProductionOrder, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(ProductionOrder::class, 'parent_id')->orderBy('id');
    }

    /** @return BelongsTo<Location, $this> */
    public function sourceLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'source_location_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function outputLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'output_location_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function consumeLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'consume_location_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return HasMany<ProductionOrderMaterial, $this> */
    public function materials(): HasMany
    {
        return $this->hasMany(ProductionOrderMaterial::class)->orderBy('line_no');
    }

    /** @return HasMany<ProductionOrderOperation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(ProductionOrderOperation::class)->orderBy('seq');
    }

    /** @return HasMany<ProductionOrderVariance, $this> */
    public function variances(): HasMany
    {
        return $this->hasMany(ProductionOrderVariance::class);
    }

    /** @return HasMany<ProductionOutput, $this> */
    public function outputs(): HasMany
    {
        return $this->hasMany(ProductionOutput::class)->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'order_type' => ProductionOrderType::class,
            'purchase_order_line_id' => 'integer',
            'consume_location_id' => 'integer',
            'parent_id' => 'integer',
            'item_id' => 'integer',
            'bom_id' => 'integer',
            'bom_snapshot' => 'array',
            'planned_qty' => 'decimal:4',
            'produced_qty' => 'decimal:4',
            'scrapped_qty' => 'decimal:4',
            'uom_id' => 'integer',
            'source_location_id' => 'integer',
            'output_location_id' => 'integer',
            'wip_location_id' => 'integer',
            'planned_date' => 'date',
            'status' => ProductionOrderStatus::class,
            'released_at' => 'datetime',
            'closed_at' => 'datetime',
            'material_cost' => 'decimal:4',
            'labour_cost' => 'decimal:4',
            'overhead_cost' => 'decimal:4',
            'external_cost' => 'decimal:4',
            'output_value' => 'decimal:4',
            'abnormal_scrap_value' => 'decimal:4',
            'variance' => 'decimal:4',
            'created_by' => 'integer',
            'closed_by' => 'integer',
        ];
    }
}
