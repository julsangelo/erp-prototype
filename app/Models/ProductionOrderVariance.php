<?php

namespace App\Models;

use App\Manufacturing\Enums\VarianceCause;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Variance of a closed production order for one cause. amount > 0 = unfavourable (debit to the variance account).
 *
 * @property int $id
 * @property int $company_id
 * @property int $production_order_id
 * @property VarianceCause $cause
 * @property string $account
 * @property string $amount
 * @property string|null $detail
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read ProductionOrder|null $order
 */
class ProductionOrderVariance extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<ProductionOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class, 'production_order_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'production_order_id' => 'integer',
            'cause' => VarianceCause::class,
            'amount' => 'decimal:4',
        ];
    }
}
