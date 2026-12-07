<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Raw CSV values are kept as strings; issues is a list of {column, level: error|warning, message}.
 *
 * @property int $id
 * @property int $import_id
 * @property int $row_no
 * @property string|null $sku
 * @property string|null $location_code
 * @property string|null $lot_no
 * @property string|null $expiry_date
 * @property string|null $qty
 * @property string|null $uom
 * @property string|null $unit_cost
 * @property int|null $item_id
 * @property int|null $location_id
 * @property list<array{column: string, level: string, message: string}>|null $issues
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read OpeningBalanceImport|null $import
 * @property-read Item|null $item
 * @property-read Location|null $location
 */
#[Fillable(['row_no', 'sku', 'location_code', 'lot_no', 'expiry_date', 'qty', 'uom', 'unit_cost', 'item_id', 'location_id', 'issues'])]
class OpeningBalanceImportRow extends Model
{
    /** @return BelongsTo<OpeningBalanceImport, $this> */
    public function import(): BelongsTo
    {
        return $this->belongsTo(OpeningBalanceImport::class, 'import_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'import_id' => 'integer',
            'row_no' => 'integer',
            'item_id' => 'integer',
            'location_id' => 'integer',
            'issues' => 'array',
        ];
    }
}
