<?php

namespace App\Models;

use App\Inventory\Enums\ItemClass;
use App\Inventory\Enums\RecordStatus;
use App\Inventory\Enums\RemovalStrategy;
use App\Inventory\Enums\Tracking;
use Carbon\CarbonInterface;
use Database\Factories\ItemFamilyFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A product family: shared defaults plus the attribute matrix its variants (full items) are generated from.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property ItemClass $item_class
 * @property int|null $category_id
 * @property int $base_uom_id
 * @property Tracking $tracking
 * @property RemovalStrategy $removal_strategy
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read ItemCategory|null $category
 * @property-read Uom|null $baseUom
 * @property-read Collection<int, ItemAttribute> $itemAttributes
 * @property-read Collection<int, Item> $variants
 */
#[Fillable(['company_id', 'code', 'name', 'item_class', 'category_id', 'base_uom_id', 'tracking', 'removal_strategy', 'status'])]
class ItemFamily extends Model
{
    /** @use HasFactory<ItemFamilyFactory> */
    use HasFactory;

    protected $attributes = [
        'item_class' => 'finished_good',
        'tracking' => 'none',
        'removal_strategy' => 'fifo',
        'status' => 'active',
    ];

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

    /** @return HasMany<ItemAttribute, $this> */
    public function itemAttributes(): HasMany
    {
        return $this->hasMany(ItemAttribute::class, 'family_id')->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<Item, $this> */
    public function variants(): HasMany
    {
        return $this->hasMany(Item::class, 'family_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_class' => ItemClass::class,
            'category_id' => 'integer',
            'base_uom_id' => 'integer',
            'tracking' => Tracking::class,
            'removal_strategy' => RemovalStrategy::class,
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
