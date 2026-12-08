<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $attribute_id
 * @property string $value
 * @property string $code
 * @property int $position
 * @property-read ItemAttribute $itemAttribute
 */
#[Fillable(['attribute_id', 'value', 'code', 'position'])]
class ItemAttributeValue extends Model
{
    /** @return BelongsTo<ItemAttribute, $this> */
    public function itemAttribute(): BelongsTo
    {
        return $this->belongsTo(ItemAttribute::class, 'attribute_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['attribute_id' => 'integer', 'position' => 'integer'];
    }
}
