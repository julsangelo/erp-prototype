<?php

namespace App\Models;

use App\Inventory\Enums\RecostMode;
use App\Inventory\Enums\RecostStatus;
use App\Inventory\Enums\RecostTrigger;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A recost run (RCJ-YYYY-NNNN). Posting is maker-checker and creates pending GL journal entries.
 *
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property RecostStatus $status
 * @property RecostTrigger $trigger
 * @property int|null $trigger_document_id
 * @property CarbonInterface $from_date
 * @property int $maker_id
 * @property int|null $move_watermark last stock move id of the job's items when the preview was built
 * @property string|null $value_difference new − old stock value over the job's items
 * @property string|null $failure_message
 * @property CarbonInterface|null $previewed_at
 * @property int|null $cancelled_by
 * @property CarbonInterface|null $cancelled_at
 * @property string|null $cancel_reason
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property string|null $idempotency_key
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read User|null $maker
 * @property-read User|null $canceller
 * @property-read StockDocument|null $triggerDocument
 * @property-read Collection<int, RecostJobItem> $items
 * @property-read Collection<int, RecostJobLine> $lines
 */
class RecostJob extends Model
{
    public const string NUMBER_PREFIX = 'RCJ';

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'queued', 'trigger' => 'manual'];

    /** The Recost jobs menu shows when the setting is on or the company has any job. */
    public static function menuVisible(): bool
    {
        return InventorySetting::recostMode() === RecostMode::Queue
            || self::query()->where('company_id', Company::current()->id)->exists();
    }

    /** @return BelongsTo<User, $this> */
    public function maker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'maker_id');
    }

    /** @return BelongsTo<User, $this> */
    public function canceller(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function triggerDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'trigger_document_id');
    }

    /** @return HasMany<RecostJobItem, $this> */
    public function items(): HasMany
    {
        return $this->hasMany(RecostJobItem::class, 'job_id');
    }

    /** @return HasMany<RecostJobLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(RecostJobLine::class, 'job_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'status' => RecostStatus::class,
            'trigger' => RecostTrigger::class,
            'trigger_document_id' => 'integer',
            'from_date' => 'date',
            'maker_id' => 'integer',
            'move_watermark' => 'integer',
            'value_difference' => 'decimal:4',
            'previewed_at' => 'datetime',
            'cancelled_by' => 'integer',
            'cancelled_at' => 'datetime',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
        ];
    }
}
