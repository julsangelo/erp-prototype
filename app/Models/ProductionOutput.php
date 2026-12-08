<?php

namespace App\Models;

use App\Manufacturing\Enums\ScrapKind;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $production_order_id
 * @property string $good_qty
 * @property string $scrap_qty
 * @property ScrapKind $scrap_kind
 * @property int|null $lot_id
 * @property int|null $document_id
 * @property int|null $backflush_document_id
 * @property string $unit_cost
 * @property string $value
 * @property string $scrap_value
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property-read Lot|null $lot
 * @property-read StockDocument|null $document
 * @property-read User|null $poster
 */
class ProductionOutput extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<Lot, $this> */
    public function lot(): BelongsTo
    {
        return $this->belongsTo(Lot::class);
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class);
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'production_order_id' => 'integer',
            'good_qty' => 'decimal:4',
            'scrap_qty' => 'decimal:4',
            'scrap_kind' => ScrapKind::class,
            'lot_id' => 'integer',
            'document_id' => 'integer',
            'backflush_document_id' => 'integer',
            'unit_cost' => 'decimal:6',
            'value' => 'decimal:4',
            'scrap_value' => 'decimal:4',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
        ];
    }
}
