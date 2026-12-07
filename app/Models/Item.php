<?php

namespace App\Models;

use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\ItemType;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use App\Inventory\Planning\LotSizing;
use Carbon\CarbonInterface;
use Database\Factories\ItemFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $company_id
 * @property int|null $family_id
 * @property string $sku
 * @property string $name
 * @property string|null $description
 * @property ItemType $type
 * @property ItemClass $item_class
 * @property int|null $category_id
 * @property int $base_uom_id
 * @property int|null $purchase_uom_id
 * @property int|null $sales_uom_id
 * @property Tracking $tracking
 * @property bool $has_expiry
 * @property int|null $shelf_life_days
 * @property int|null $expiry_alert_days
 * @property RemovalStrategy $removal_strategy
 * @property CostingMethod $costing_method
 * @property string|null $standard_cost
 * @property string $average_cost
 * @property bool $is_purchasable
 * @property bool $is_sellable
 * @property bool $is_manufactured
 * @property bool $qc_required
 * @property string|null $barcode
 * @property RecordStatus $status
 * @property CarbonInterface|null $costing_locked_at
 * @property CarbonInterface|null $base_uom_locked_at
 * @property int $low_level_code
 * @property int $lead_time_days
 * @property string $safety_stock
 * @property LotSizing $lot_sizing
 * @property string|null $lot_size
 * @property string|null $moq
 * @property string|null $order_multiple
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read ItemCategory|null $category
 * @property-read Uom|null $baseUom
 * @property-read Uom|null $purchaseUom
 * @property-read Uom|null $salesUom
 * @property-read Collection<int, ItemUomConversion> $conversions
 * @property-read Collection<int, ReorderRule> $reorderRules
 * @property-read Collection<int, StockBalance> $balances
 * @property-read ItemValuation|null $valuation
 * @property-read ItemFamily|null $family
 * @property-read Collection<int, ItemAttributeValue> $attributeValues
 */
#[Fillable([
    'company_id', 'family_id', 'sku', 'name', 'description', 'type', 'item_class', 'category_id', 'base_uom_id', 'purchase_uom_id',
    'sales_uom_id', 'tracking', 'has_expiry', 'shelf_life_days', 'expiry_alert_days', 'removal_strategy',
    'costing_method', 'standard_cost', 'is_purchasable', 'is_sellable', 'is_manufactured', 'qc_required', 'barcode',
    'status',
])]
class Item extends Model
{
    /** @use HasFactory<ItemFactory> */
    use HasFactory;

    protected $attributes = [
        'type' => 'stockable',
        'tracking' => 'none',
        'removal_strategy' => 'fifo',
        'costing_method' => 'moving_average',
        'average_cost' => '0',
        'status' => 'active',
        'low_level_code' => 0,
        'lead_time_days' => 0,
        'safety_stock' => '0',
        'lot_sizing' => 'lot_for_lot',
    ];

    public function isLotTracked(): bool
    {
        return $this->tracking === Tracking::Lot;
    }

    public function isSerialTracked(): bool
    {
        return $this->tracking === Tracking::Serial;
    }

    public function label(): string
    {
        return "{$this->sku} · {$this->name}";
    }

    /** @return BelongsTo<ItemFamily, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(ItemFamily::class, 'family_id');
    }

    /** @return BelongsToMany<ItemAttributeValue, $this> */
    public function attributeValues(): BelongsToMany
    {
        return $this->belongsToMany(ItemAttributeValue::class, 'item_variant_values', 'item_id', 'attribute_value_id');
    }

    /**
     * Values in attribute order, e.g. "320 g / Bottle"; null for items outside a family.
     * Needs attributeValues.itemAttribute loaded to avoid per-row queries.
     */
    public function variantLabel(): ?string
    {
        if ($this->family_id === null) {
            return null;
        }

        return $this->attributeValues
            ->sortBy(fn (ItemAttributeValue $value): array => [$value->itemAttribute->position, $value->itemAttribute->id])
            ->map(fn (ItemAttributeValue $value): string => $value->value)
            ->implode(' / ') ?: null;
    }

    /** @return BelongsTo<ItemCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ItemCategory::class, 'category_id');
    }

    /** @return BelongsTo<Uom, $this> */
    public function baseUom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'base_uom_id');
    }

    /** @return BelongsTo<Uom, $this> */
    public function purchaseUom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'purchase_uom_id');
    }

    /** @return BelongsTo<Uom, $this> */
    public function salesUom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'sales_uom_id');
    }

    /** @return HasMany<ItemUomConversion, $this> */
    public function conversions(): HasMany
    {
        return $this->hasMany(ItemUomConversion::class);
    }

    /** @return HasMany<ReorderRule, $this> */
    public function reorderRules(): HasMany
    {
        return $this->hasMany(ReorderRule::class);
    }

    /** @return HasMany<StockBalance, $this> */
    public function balances(): HasMany
    {
        return $this->hasMany(StockBalance::class);
    }

    /** @return HasOne<ItemValuation, $this> */
    public function valuation(): HasOne
    {
        return $this->hasOne(ItemValuation::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'type' => ItemType::class,
            'item_class' => ItemClass::class,
            'family_id' => 'integer',
            'category_id' => 'integer',
            'base_uom_id' => 'integer',
            'purchase_uom_id' => 'integer',
            'sales_uom_id' => 'integer',
            'tracking' => Tracking::class,
            'has_expiry' => 'boolean',
            'shelf_life_days' => 'integer',
            'expiry_alert_days' => 'integer',
            'removal_strategy' => RemovalStrategy::class,
            'costing_method' => CostingMethod::class,
            'standard_cost' => 'decimal:6',
            'average_cost' => 'decimal:6',
            'is_purchasable' => 'boolean',
            'is_sellable' => 'boolean',
            'is_manufactured' => 'boolean',
            'qc_required' => 'boolean',
            'status' => RecordStatus::class,
            'costing_locked_at' => 'datetime',
            'base_uom_locked_at' => 'datetime',
            'low_level_code' => 'integer',
            'lead_time_days' => 'integer',
            'safety_stock' => 'decimal:4',
            'lot_sizing' => LotSizing::class,
            'lot_size' => 'decimal:4',
            'moq' => 'decimal:4',
            'order_multiple' => 'decimal:4',
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
