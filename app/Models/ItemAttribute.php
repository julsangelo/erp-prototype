<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $family_id
 * @property string $name
 * @property int $position
 * @property-read ItemFamily $family
 * @property-read Collection<int, ItemAttributeValue> $values
 */
#[Fillable(['family_id', 'name', 'position'])]
class ItemAttribute extends Model
{
    /** @return BelongsTo<ItemFamily, $this> */
    public function family(): BelongsTo
    {
        return $this->belongsTo(ItemFamily::class, 'family_id');
    }

    /** @return HasMany<ItemAttributeValue, $this> */
    public function values(): HasMany
    {
        return $this->hasMany(ItemAttributeValue::class, 'attribute_id')->orderBy('position')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['family_id' => 'integer', 'position' => 'integer'];
    }
}
