<?php

namespace App\Models;

use App\Inventory\Enums\LotStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int $item_id
 * @property string $lot_no
 * @property CarbonInterface|null $mfg_date
 * @property CarbonInterface|null $expiry_date
 * @property string|null $supplier_lot_no
 * @property LotStatus $qc_status
 * @property list<array{test: string, spec: string|null, result: string|null, status: string}>|null $qc_tests QC results; status pass|fail|pending.
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Item|null $item
 */
#[Fillable(['company_id', 'item_id', 'lot_no', 'mfg_date', 'expiry_date', 'supplier_lot_no', 'qc_status', 'qc_tests'])]
class Lot extends Model
{
    protected $attributes = [
        'qc_status' => 'released',
    ];

    public function isAvailable(): bool
    {
        return $this->qc_status === LotStatus::Released;
    }

    public function hasPendingTests(): bool
    {
        foreach ($this->qc_tests ?? [] as $test) {
            if ($test['status'] === 'pending') {
                return true;
            }
        }

        return false;
    }

    /** @return BelongsTo<Item, $this> */
    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'item_id' => 'integer',
            'mfg_date' => 'date',
            'expiry_date' => 'date',
            'qc_status' => LotStatus::class,
            'qc_tests' => 'array',
        ];
    }
}
