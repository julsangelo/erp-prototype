<?php

namespace App\Models;

use App\Purchasing\Enums\LandedCostKind;
use App\Purchasing\Enums\LandedCostStatus;
use App\Purchasing\Enums\SplitMethod;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * An import shipment (SHP) or local landed cost (LC): charges spread over posted goods receipt lines.
 *
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property LandedCostKind $kind
 * @property LandedCostStatus $status
 * @property SplitMethod $split_method
 * @property CarbonInterface $posting_date
 * @property string|null $reference
 * @property string|null $notes
 * @property string $total_cost
 * @property string $total_input_vat
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property int|null $cancelled_by
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancel_reason
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, LandedCostLine> $lines
 * @property-read Collection<int, LandedCostCharge> $charges
 * @property-read Collection<int, LandedCostAllocation> $allocations
 * @property-read User|null $creator
 */
class LandedCost extends Model
{
    protected $attributes = [
        'status' => 'draft',
        'total_cost' => '0',
        'total_input_vat' => '0',
    ];

    /** @return HasMany<LandedCostLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(LandedCostLine::class)->orderBy('id');
    }

    /** @return HasMany<LandedCostCharge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(LandedCostCharge::class)->orderBy('id');
    }

    /** @return HasMany<LandedCostAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(LandedCostAllocation::class)->orderBy('id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'kind' => LandedCostKind::class,
            'status' => LandedCostStatus::class,
            'split_method' => SplitMethod::class,
            'posting_date' => 'date',
            'total_cost' => 'decimal:4',
            'total_input_vat' => 'decimal:4',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'cancelled_by' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }
}
