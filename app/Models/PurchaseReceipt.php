<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Delivery confirmation of a non-stock or asset purchase order line: no stock move, only a
 * Dr expense / asset clearing, Cr GRNI journal line.
 *
 * @property int $id
 * @property int $company_id
 * @property int $purchase_order_line_id
 * @property string $qty
 * @property CarbonInterface $received_at
 * @property int|null $received_by
 * @property string|null $note
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseOrderLine|null $line
 * @property-read User|null $receiver
 */
#[Fillable(['purchase_order_line_id', 'qty', 'received_at', 'received_by', 'note'])]
class PurchaseReceipt extends Model
{
    /** @return BelongsTo<PurchaseOrderLine, $this> */
    public function line(): BelongsTo
    {
        return $this->belongsTo(PurchaseOrderLine::class, 'purchase_order_line_id');
    }

    /** @return BelongsTo<User, $this> */
    public function receiver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'received_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'purchase_order_line_id' => 'integer',
            'qty' => 'decimal:4',
            'received_at' => 'date',
            'received_by' => 'integer',
        ];
    }
}
