<?php

namespace App\Models;

use App\Inventory\Enums\DocumentStatus;
use App\Inventory\Enums\DocumentType;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use LogicException;

/**
 * @property int $id
 * @property int $company_id
 * @property DocumentType $doc_type
 * @property string $number
 * @property DocumentStatus $status
 * @property CarbonInterface $posting_date
 * @property string|null $reference
 * @property string|null $partner_name
 * @property int|null $reason_code_id
 * @property int|null $from_location_id
 * @property int|null $to_location_id
 * @property string|null $source_type
 * @property int|null $source_id
 * @property int|null $reversal_of_id
 * @property int|null $reversed_by_id
 * @property string|null $notes
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $submitted_by
 * @property CarbonInterface|null $submitted_at
 * @property int|null $approved_by
 * @property CarbonInterface|null $approved_at
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property int|null $cancelled_by
 * @property CarbonInterface|null $cancelled_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, StockDocumentLine> $lines
 * @property-read Collection<int, StockMove> $moves
 * @property-read ReasonCode|null $reasonCode
 * @property-read Location|null $fromLocation
 * @property-read Location|null $toLocation
 * @property-read StockDocument|null $reversalOf
 * @property-read StockDocument|null $reversedBy
 * @property-read User|null $creator
 * @property-read Model|null $source
 */
#[Fillable(['doc_type', 'posting_date', 'reference', 'partner_name', 'reason_code_id', 'from_location_id', 'to_location_id', 'notes'])]
class StockDocument extends Model
{
    protected $attributes = [
        'status' => 'draft',
    ];

    public function isDraft(): bool
    {
        return $this->status === DocumentStatus::Draft;
    }

    public function isReversal(): bool
    {
        return $this->reversal_of_id !== null;
    }

    /** Whether the stored status makes the document read-only (lines and amounts frozen). */
    public function isLocked(): bool
    {
        $status = $this->getOriginal('status');

        return in_array($status, [DocumentStatus::Posted, DocumentStatus::InTransit, DocumentStatus::Cancelled], true);
    }

    /**
     * Maker-checker: the creator, the last editor and the submitter all prepared the document,
     * so none of them may approve it.
     */
    public function wasPreparedBy(User $user): bool
    {
        if (in_array($user->id, [$this->created_by, $this->updated_by, $this->submitted_by], true)) {
            return true;
        }

        // An opening balance is prepared by whoever uploaded the file, even when someone else posted it.
        return $this->source_type === (new OpeningBalanceImport)->getMorphClass()
            && $this->source_id !== null
            && OpeningBalanceImport::query()->whereKey($this->source_id)->where('created_by', $user->id)->exists();
    }

    protected static function booted(): void
    {
        static::updating(function (self $document): void {
            $status = $document->getOriginal('status');

            if (! in_array($status, [DocumentStatus::Posted, DocumentStatus::Cancelled], true)) {
                return;
            }

            // A posted document only gets the link to its reversal; everything else is final.
            if (array_diff(array_keys($document->getDirty()), ['reversed_by_id', 'updated_at']) !== []) {
                throw new LogicException("{$document->number} is {$status->value} and cannot be changed. Post a reversal instead.");
            }
        });

        static::deleting(function (self $document): void {
            if ($document->getOriginal('status') !== DocumentStatus::Draft) {
                throw new LogicException("{$document->number} cannot be deleted. Cancel or reverse it instead.");
            }
        });
    }

    /** @return HasMany<StockDocumentLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(StockDocumentLine::class, 'document_id')->orderBy('line_no');
    }

    /** @return HasMany<StockMove, $this> */
    public function moves(): HasMany
    {
        return $this->hasMany(StockMove::class, 'document_id');
    }

    /** @return BelongsTo<ReasonCode, $this> */
    public function reasonCode(): BelongsTo
    {
        return $this->belongsTo(ReasonCode::class);
    }

    /** @return BelongsTo<Location, $this> */
    public function fromLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'from_location_id');
    }

    /** @return BelongsTo<Location, $this> */
    public function toLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'to_location_id');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function reversalOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversal_of_id');
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function reversedBy(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reversed_by_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return MorphTo<Model, $this> */
    public function source(): MorphTo
    {
        return $this->morphTo();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'doc_type' => DocumentType::class,
            'status' => DocumentStatus::class,
            'posting_date' => 'date',
            'reason_code_id' => 'integer',
            'from_location_id' => 'integer',
            'to_location_id' => 'integer',
            'source_id' => 'integer',
            'reversal_of_id' => 'integer',
            'reversed_by_id' => 'integer',
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'submitted_by' => 'integer',
            'submitted_at' => 'datetime',
            'approved_by' => 'integer',
            'approved_at' => 'datetime',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'cancelled_by' => 'integer',
            'cancelled_at' => 'datetime',
        ];
    }
}
