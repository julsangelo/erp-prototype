<?php

namespace App\Models;

use App\Inventory\Enums\RecordStatus;
use Carbon\CarbonInterface;
use Database\Factories\WarehouseFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $code
 * @property string $name
 * @property string|null $address
 * @property int|null $worksite_id
 * @property-read Worksite|null $worksite
 * @property RecordStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, Location> $locations
 */
#[Fillable(['company_id', 'code', 'name', 'address', 'status', 'worksite_id'])]
class Warehouse extends Model
{
    /** @use HasFactory<WarehouseFactory> */
    use HasFactory;

    protected $attributes = [
        'status' => 'active',
    ];

    /** @return BelongsTo<Worksite, $this> */
    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class);
    }

    /** @return HasMany<Location, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(Location::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'worksite_id' => 'integer',
            'status' => RecordStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
        ];
    }
}
