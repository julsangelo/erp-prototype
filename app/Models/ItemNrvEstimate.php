<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Net realisable value per base unit, entered on the stock valuation report.
 *
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property string $nrv_per_unit
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
#[Fillable(['company_id', 'item_id', 'nrv_per_unit', 'updated_by'])]
class ItemNrvEstimate extends Model
{
    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'nrv_per_unit' => 'decimal:6',
            'updated_by' => 'integer',
        ];
    }
}
