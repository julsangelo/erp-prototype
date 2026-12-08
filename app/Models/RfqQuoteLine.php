<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $quote_id
 * @property int $rfq_line_id
 * @property string|null $unit_price
 * @property string|null $min_qty
 * @property-read RfqQuote|null $quote
 * @property-read RfqLine|null $rfqLine
 */
class RfqQuoteLine extends Model
{
    /** @return BelongsTo<RfqQuote, $this> */
    public function quote(): BelongsTo
    {
        return $this->belongsTo(RfqQuote::class, 'quote_id');
    }

    /** @return BelongsTo<RfqLine, $this> */
    public function rfqLine(): BelongsTo
    {
        return $this->belongsTo(RfqLine::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'quote_id' => 'integer',
            'rfq_line_id' => 'integer',
            'unit_price' => 'decimal:6',
            'min_qty' => 'decimal:4',
        ];
    }
}
