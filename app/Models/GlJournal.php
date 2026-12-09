<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One balanced general-ledger journal per source document, created by "Post to GL": numbered GL-YYYY-NNNN,
 * dated the latest entry date (period YYYY-MM), with one debit and one credit line per journal entry.
 *
 * @property int $id
 * @property int $company_id
 * @property string|null $number GL-YYYY-NNNN (null on journals posted before the built-in ledger)
 * @property string|null $period YYYY-MM
 * @property string $source_type
 * @property int|null $source_id
 * @property string|null $source_label
 * @property CarbonInterface $entry_date
 * @property string $total
 * @property int $entry_count
 * @property int|null $posted_by
 * @property CarbonInterface $posted_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 */
class GlJournal extends Model
{
    protected $guarded = ['id'];

    /** @return HasMany<GlJournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(GlJournalLine::class)->orderBy('id');
    }

    /** @return HasMany<InventoryJournalEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(InventoryJournalEntry::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'source_id' => 'integer',
            'entry_date' => 'date',
            'total' => 'decimal:4',
            'entry_count' => 'integer',
            'posted_by' => 'integer',
            'posted_at' => 'datetime',
        ];
    }
}
