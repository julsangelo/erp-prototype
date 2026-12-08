<?php

namespace App\Models;

use App\Purchasing\Enums\RfqQuoteStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $rfq_id
 * @property int $supplier_id
 * @property RfqQuoteStatus $status
 * @property string $currency
 * @property string $fx_rate
 * @property int|null $lead_time_days
 * @property int|null $payment_terms_days
 * @property CarbonInterface|null $valid_until
 * @property string|null $notes
 * @property CarbonInterface|null $replied_at
 * @property-read Rfq|null $rfq
 * @property-read Supplier|null $supplier
 * @property-read Collection<int, RfqQuoteLine> $lines
 */
class RfqQuote extends Model
{
    protected $attributes = [
        'status' => 'invited',
        'currency' => 'PHP',
        'fx_rate' => '1',
    ];

    /** @return BelongsTo<Rfq, $this> */
    public function rfq(): BelongsTo
    {
        return $this->belongsTo(Rfq::class);
    }

    /** @return BelongsTo<Supplier, $this> */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /** @return HasMany<RfqQuoteLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(RfqQuoteLine::class, 'quote_id')->orderBy('id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'rfq_id' => 'integer',
            'supplier_id' => 'integer',
            'status' => RfqQuoteStatus::class,
            'fx_rate' => 'decimal:6',
            'lead_time_days' => 'integer',
            'payment_terms_days' => 'integer',
            'valid_until' => 'date',
            'replied_at' => 'datetime',
        ];
    }
}
