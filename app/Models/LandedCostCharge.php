<?php

namespace App\Models;

use App\Purchasing\Enums\ChargeTreatment;
use App\Purchasing\Enums\ChargeType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $landed_cost_id
 * @property ChargeType $charge_type
 * @property int|null $supplier_id
 * @property string|null $description
 * @property string $currency
 * @property string $fx_rate
 * @property string $amount
 * @property string $amount_php
 * @property ChargeTreatment $treatment
 * @property-read Supplier|null $supplier
 */
#[Fillable(['charge_type', 'supplier_id', 'description', 'currency', 'fx_rate', 'amount', 'amount_php', 'treatment'])]
class LandedCostCharge extends Model
{
    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'landed_cost_id' => 'integer',
            'charge_type' => ChargeType::class,
            'supplier_id' => 'integer',
            'fx_rate' => 'decimal:6',
            'amount' => 'decimal:4',
            'amount_php' => 'decimal:4',
            'treatment' => ChargeTreatment::class,
        ];
    }
}
