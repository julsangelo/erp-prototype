<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One material planning run: its parameters, who ran it and when, and summary stats.
 *
 * @property int $id
 * @property int $company_id
 * @property int $horizon_weeks
 * @property string $demand_source forecast_and_orders|orders_only
 * @property int $warehouse_id
 * @property CarbonInterface $start_week
 * @property string $status
 * @property int|null $run_by
 * @property CarbonInterface $run_at
 * @property array{items?: int, planned?: int, make?: int, buy?: int, exceptions?: int}|null $stats
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Warehouse|null $warehouse
 * @property-read User|null $runner
 * @property-read Collection<int, MrpPlannedOrder> $plannedOrders
 * @property-read Collection<int, MrpBucket> $buckets
 */
class MrpRun extends Model
{
    public const array DEMAND_SOURCES = ['forecast_and_orders', 'orders_only'];

    public const array HORIZONS = [4, 8, 13];

    protected $guarded = ['id'];

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<User, $this> */
    public function runner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'run_by');
    }

    /** @return HasMany<MrpPlannedOrder, $this> */
    public function plannedOrders(): HasMany
    {
        return $this->hasMany(MrpPlannedOrder::class, 'run_id');
    }

    /** @return HasMany<MrpBucket, $this> */
    public function buckets(): HasMany
    {
        return $this->hasMany(MrpBucket::class, 'run_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'horizon_weeks' => 'integer',
            'warehouse_id' => 'integer',
            'start_week' => 'date',
            'run_by' => 'integer',
            'run_at' => 'datetime',
            'stats' => 'array',
        ];
    }
}
