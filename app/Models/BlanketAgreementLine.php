<?php

namespace App\Models;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $agreement_id
 * @property int $item_id
 * @property int $uom_id
 * @property string $qty_agreed
 * @property string $qty_called_off
 * @property string $unit_price
 * @property string|null $min_call_off_qty
 * @property string $overrun_pct
 * @property-read BlanketAgreement|null $agreement
 * @property-read Item|null $item
 * @property-read Uom|null $uom
 */
class BlanketAgreementLine extends Model
{
    protected $attributes = [
        'qty_called_off' => '0',
        'overrun_pct' => '0',
    ];

    /** Most that may be called off: the agreed qty plus the over-run allowance. */
    public function cap(): BigDecimal
    {
        return BigDecimal::of($this->qty_agreed)
            ->multipliedBy(BigDecimal::of($this->overrun_pct)->dividedBy(100, 12)->plus(1))
            ->toScale(4, RoundingMode::HalfUp);
    }

    public function remaining(): BigDecimal
    {
        $left = $this->cap()->minus($this->qty_called_off);

        return $left->isNegative() ? BigDecimal::zero() : $left;
    }

    /** @return BelongsTo<BlanketAgreement, $this> */
    public function agreement(): BelongsTo
    {
        return $this->belongsTo(BlanketAgreement::class, 'agreement_id');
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
            'agreement_id' => 'integer',
            'item_id' => 'integer',
            'uom_id' => 'integer',
            'qty_agreed' => 'decimal:4',
            'qty_called_off' => 'decimal:4',
            'unit_price' => 'decimal:6',
            'min_call_off_qty' => 'decimal:4',
            'overrun_pct' => 'decimal:4',
        ];
    }
}
