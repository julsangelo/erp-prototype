<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Acceptance of (part of) a service line: `pct_accepted` is this acceptance's share, `cumulative_pct`
 * the line's total accepted so far (never above 100).
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_order_line_id
 * @property string $pct_accepted
 * @property string $cumulative_pct
 * @property int|null $accepted_by
 * @property CarbonInterface $accepted_at
 * @property string|null $note
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseOrderLine|null $line
 * @property-read User|null $acceptor
 */
#[Fillable(['purchase_order_line_id', 'pct_accepted', 'cumulative_pct', 'accepted_by', 'accepted_at', 'note'])]
class ServiceAcceptance extends Model
{
    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function acceptor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'purchase_order_line_id' => 'integer',
            'pct_accepted' => 'decimal:4',
            'cumulative_pct' => 'decimal:4',
            'accepted_by' => 'integer',
            'accepted_at' => 'date',
        ];
    }
}
