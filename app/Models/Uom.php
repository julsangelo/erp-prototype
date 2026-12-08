<?php

namespace App\Models;

use App\Inventory\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\UomFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $category_id
 * @property string $name
 * @property string $symbol
 * @property string $ratio Ratio to the category reference unit, decimal(18,8).
 * @property int $rounding_precision
 * @property bool $is_reference
 * @property string|null $barcode
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read UomCategory|null $category
 */
#[Fillable(['company_id', 'category_id', 'name', 'symbol', 'ratio', 'rounding_precision', 'is_reference', 'barcode', 'status'])]
class Uom extends Model
{
    /** @use HasFactory<UomFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => 'active',
    ];

    /** @return BelongsTo<UomCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(UomCategory::class, 'category_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'category_id' => 'integer',
            'ratio' => 'decimal:8',
            'rounding_precision' => 'integer',
            'is_reference' => 'boolean',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
