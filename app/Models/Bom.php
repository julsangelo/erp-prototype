<?php

namespace App\Models;

use App\Manufacturing\Enums\BomStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of a bill of materials. Only drafts are editable; one active version per item.
 *
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property int $item_id
 * @property int $version
 * @property BomStatus $status
 * @property string $output_qty
 * @property int $output_uom_id
 * @property CarbonInterface|null $effective_from
 * @property string|null $notes
 * @property string|null $change_note
 * @property int|null $created_by
 * @property int|null $activated_by
 * @property CarbonInterface|null $activated_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 * @property-read Uom|null $outputUom
 * @property-read Collection<int, BomLine> $lines
 * @property-read Collection<int, BomOutput> $outputs
 * @property-read Collection<int, BomOperation> $operations
 */
class Bom extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'draft'];

    public function isDraft(): bool
    {
        return $this->status === BomStatus::Draft;
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function outputUom(): BelongsTo
    {
        return $this->belongsTo(Uom::class, 'output_uom_id');
    }

    /** @return HasMany<BomLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(BomLine::class)->orderBy('line_no');
    }

    /** @return HasMany<BomOutput, $this> */
    public function outputs(): HasMany
    {
        return $this->hasMany(BomOutput::class)->orderBy('id');
    }

    /** @return HasMany<BomOperation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(BomOperation::class)->orderBy('seq');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'version' => 'integer',
            'status' => BomStatus::class,
            'output_qty' => 'decimal:4',
            'output_uom_id' => 'integer',
            'effective_from' => 'date',
            'activated_at' => 'datetime',
            'created_by' => 'integer',
            'activated_by' => 'integer',
        ];
    }
}
