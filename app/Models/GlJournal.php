<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One balanced general-ledger journal per source document, created by "Post to GL".
 *
 * @property int $id
 * @property int $company_id
 * @property string $source_type
 * @property string|null $number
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

    /** @return HasMany<InventoryJournalEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(InventoryJournalEntry::class);
    }

    /** @return HasMany<GlJournalLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(GlJournalLine::class, 'journal_id');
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
