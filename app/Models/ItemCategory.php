<?php

namespace App\Models;

use App\Inventory\Enums\CostingMethod;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use Carbon\CarbonInterface;
use Database\Factories\ItemCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Account overrides are stored in account_role_mappings; an absent mapping inherits from the parent, then company default.
 *
 * @property int $id
 * @property int $company_id
 * @property int|null $parent_id
 * @property string $name
 * @property string $code
 * @property CostingMethod|null $default_costing_method
 * @property RemovalStrategy|null $removal_strategy
 * @property Tracking|null $default_tracking
 * @property int|null $shelf_life_days
 * @property string|null $inventory_account Legacy database compatibility; canonical mapping is account_role_mappings.
 * @property string|null $cogs_account
 * @property string|null $grni_account
 * @property string|null $adjustment_account
 * @property string|null $loss_account
 * @property string|null $wip_account
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read ItemCategory|null $parent
 * @property-read Collection<int, ItemCategory> $children
 * @property-read Collection<int, Item> $items
 */
#[Fillable([
    'company_id', 'parent_id', 'name', 'code', 'default_costing_method', 'removal_strategy', 'default_tracking',
    'shelf_life_days', 'inventory_account', 'cogs_account', 'grni_account', 'adjustment_account', 'loss_account', 'wip_account', 'status',
])]
class ItemCategory extends Model
{
    /** @use HasFactory<ItemCategoryFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => 'active',
    ];

    /** @return BelongsTo<ItemCategory, $this> */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<ItemCategory, $this> */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<Item, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(Item::class, 'category_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'parent_id' => 'integer',
            'default_costing_method' => CostingMethod::class,
            'removal_strategy' => RemovalStrategy::class,
            'default_tracking' => Tracking::class,
            'shelf_life_days' => 'integer',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
