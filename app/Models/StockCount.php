<?php

namespace App\Models;

use App\Inventory\Enums\CountStatus;
use App\Inventory\Enums\CountType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property string $name
 * @property CountType $count_type
 * @property int $warehouse_id
 * @property int|null $location_id
 * @property CountStatus $status
 * @property CarbonInterface|null $snapshot_at
 * @property string|null $counters
 * @property int|null $created_by
 * @property int|null $submitted_by
 * @property CarbonInterface|null $submitted_at
 * @property int|null $approved_by
 * @property CarbonInterface|null $approved_at
 * @property int|null $adjustment_document_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, StockCountLine> $lines
 * @property-read Warehouse|null $warehouse
 * @property-read Location|null $location
 * @property-read User|null $creator
 * @property-read StockDocument|null $adjustmentDocument
 */
#[Fillable(['name', 'count_type', 'warehouse_id', 'location_id', 'counters'])]
class StockCount extends Model
{
    /** @return HasMany<StockCountLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockCountLine::class)->orderBy('id');
    }

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function adjustmentDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'adjustment_document_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'count_type' => CountType::class,
            'warehouse_id' => 'integer',
            'location_id' => 'integer',
            'status' => CountStatus::class,
            'snapshot_at' => 'datetime',
            'created_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'adjustment_document_id' => 'integer',
        ];
    }
}
