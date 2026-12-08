<?php

namespace App\Models;

use App\Inventory\Planning\PlannedOrderType;
use App\Inventory\Planning\PlanningException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A planned Make/Buy order from a run, or (supply_type set) an exception message about existing supply.
 * Unfirmed rows are replaced by the next run; firmed rows link to the production order / purchase request.
 *
 * @property int $id
 * @property int $company_id
 * @property int $run_id
 * @property int $item_id
 * @property PlannedOrderType $type
 * @property string $qty
 * @property int $uom_id
 * @property CarbonInterface|null $release_date
 * @property CarbonInterface $due_date
 * @property PlanningException|null $exception
 * @property string|null $exception_note
 * @property int $level
 * @property string|null $supply_type
 * @property int|null $supply_id
 * @property string|null $firmed_as_type
 * @property int|null $firmed_as_id
 * @property int|null $firmed_by
 * @property CarbonInterface|null $firmed_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read MrpRun|null $run
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 */
class MrpPlannedOrder extends Model
{
    protected $guarded = ['id'];

    public function isFirmed(): bool
    {
        return $this->firmed_at !== null;
    }

    /** A real planned order (not a message about existing supply) that has not been firmed yet. */
    public function isFirmable(): bool
    {
        return $this->firmed_at === null && $this->supply_type === null;
    }

    /** @return BelongsTo<MrpRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(MrpRun::class, 'run_id');
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return BelongsTo<Uom, $this> */
    public function uom(): BelongsTo
    {
        return $this->belongsTo(Uom::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'run_id' => 'integer',
            'item_id' => 'integer',
            'type' => PlannedOrderType::class,
            'qty' => 'decimal:4',
            'uom_id' => 'integer',
            'release_date' => 'date',
            'due_date' => 'date',
            'exception' => PlanningException::class,
            'level' => 'integer',
            'supply_id' => 'integer',
            'firmed_as_id' => 'integer',
            'firmed_by' => 'integer',
            'firmed_at' => 'datetime',
        ];
    }
}
