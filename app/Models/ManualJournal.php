<?php

namespace App\Models;

use App\Accounting\Enums\ManualJournalKind;
use App\Accounting\Enums\ManualJournalStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A journal entered by hand: GL opening balances (kind opening, OBJ-YYYY-NNNN) now, manual journals (kind manual,
 * JV-YYYY-NNNN) in phase 3. Prepared as a draft, posted by another user through AccountingJournal (source type
 * 'manual_journal'). Control accounts never appear on its lines.
 *
 * @property int $id
 * @property int $company_id
 * @property ManualJournalKind $kind
 * @property string $number
 * @property CarbonInterface $entry_date
 * @property string|null $memo
 * @property ManualJournalStatus $status
 * @property int|null $created_by
 * @property int|null $updated_by
 * @property int|null $posted_by
 * @property CarbonInterface|null $posted_at
 * @property int|null $reversed_by
 * @property CarbonInterface|null $reversed_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Collection<int, ManualJournalLine> $lines
 * @property-read User|null $creator
 * @property-read User|null $poster
 */
class ManualJournal extends Model
{
    public const string SOURCE_TYPE = 'manual_journal';

    protected $guarded = ['id'];

    /** @return HasMany<ManualJournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(ManualJournalLine::class)->orderBy('line_no');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsTo<User, $this> */
    public function poster(): BelongsTo
    {
        return $this->belongsTo(User::class, 'posted_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'kind' => ManualJournalKind::class,
            'entry_date' => 'date',
            'status' => ManualJournalStatus::class,
            'created_by' => 'integer',
            'updated_by' => 'integer',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
            'reversed_by' => 'integer',
            'reversed_at' => 'datetime',
        ];
    }
}
