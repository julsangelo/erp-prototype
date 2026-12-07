<?php

namespace App\Models;

use App\Purchasing\Enums\RfqStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property int|null $request_id
 * @property RfqStatus $status
 * @property CarbonInterface|null $reply_by
 * @property string $currency
 * @property string|null $notes
 * @property CarbonInterface|null $sent_at
 * @property CarbonInterface|null $closed_at
 * @property CarbonInterface|null $awarded_at
 * @property int|null $awarded_quote_id
 * @property int|null $awarded_by
 * @property CarbonInterface|null $cancelled_at
 * @property int|null $cancelled_by
 * @property string|null $cancel_reason
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read PurchaseRequest|null $request
 * @property-read Collection<int, RfqLine> $lines
 * @property-read Collection<int, RfqQuote> $quotes
 * @property-read User|null $creator
 */
class Rfq extends Model
{
    protected $attributes = [
        'status' => 'draft',
        'currency' => 'PHP',
    ];

    /** @return BelongsTo<PurchaseRequest, $this> */
    public function request(): BelongsTo
    {
        return $this->belongsTo(PurchaseRequest::class, 'request_id');
    }

    /** @return HasMany<RfqLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(RfqLine::class)->orderBy('id');
    }

    /** @return HasMany<RfqQuote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(RfqQuote::class)->orderBy('id');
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
            'request_id' => 'integer',
            'status' => RfqStatus::class,
            'reply_by' => 'date',
            'sent_at' => 'datetime',
            'closed_at' => 'datetime',
            'awarded_at' => 'datetime',
            'awarded_quote_id' => 'integer',
            'awarded_by' => 'integer',
            'cancelled_at' => 'datetime',
            'cancelled_by' => 'integer',
        ];
    }
}
