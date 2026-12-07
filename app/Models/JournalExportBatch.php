<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A CSV export of journal entries for outside accounting software. Its entries are locked (status exported);
 * the batch can be downloaded again.
 *
 * @property int $id
 * @property int $company_id
 * @property string $number
 * @property array<string, mixed>|null $filters
 * @property int $entry_count
 * @property string $total
 * @property int|null $exported_by
 * @property CarbonInterface $exported_at
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read User|null $exporter
 */
class JournalExportBatch extends Model
{
    protected $guarded = ['id'];

    /** @return HasMany<InventoryJournalEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(InventoryJournalEntry::class, 'export_batch_id');
    }

    /** @return BelongsTo<User, $this> */
    public function exporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'filters' => 'array',
            'entry_count' => 'integer',
            'total' => 'decimal:4',
            'exported_by' => 'integer',
            'exported_at' => 'datetime',
        ];
    }
}
