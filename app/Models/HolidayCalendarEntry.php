<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\HolidayCalendarEntryFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int|null $worksite_id
 * @property CarbonImmutable $date
 * @property string $label
 * @property string $classification
 * @property string $source
 * @property string|null $reference
 * @property bool $is_active
 * @property-read Worksite|null $worksite
 */
#[Fillable(['worksite_id', 'date', 'label', 'classification', 'source', 'reference', 'is_active'])]
class HolidayCalendarEntry extends Model
{
    /** @use HasFactory<HolidayCalendarEntryFactory> */
    use HasFactory;

    protected $attributes = ['is_active' => true];

    /** @return BelongsTo<Worksite, $this> */
    public function worksite(): BelongsTo
    {
        return $this->belongsTo(Worksite::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer', 'worksite_id' => 'integer',
            'date' => 'immutable_date:Y-m-d', 'is_active' => 'boolean',
        ];
    }
}
