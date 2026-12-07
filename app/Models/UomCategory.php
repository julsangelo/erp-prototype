<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\UomCategoryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $name
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, Uom> $uoms
 */
#[Fillable(['company_id', 'name'])]
class UomCategory extends Model
{
    /** @use HasFactory<UomCategoryFactory> */
    use HasFactory;

    /** @return HasMany<Uom, $this> */
    public function uoms(): HasMany
    {
        return $this->hasMany(Uom::class, 'category_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['company_id' => 'integer'];
    }
}
