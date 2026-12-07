<?php

namespace App\Models;

use App\Inventory\Enums\OpeningBalanceStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $company_id
 * @property string $file_name
 * @property CarbonInterface $balance_date
 * @property int $warehouse_id
 * @property string $counter_account
 * @property OpeningBalanceStatus $status
 * @property array<string, int|string>|null $stats
 * @property int|null $created_by
 * @property int|null $document_id
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Warehouse|null $warehouse
 * @property-read StockDocument|null $document
 * @property-read Collection<int, OpeningBalanceImportRow> $rows
 */
#[Fillable(['company_id', 'file_name', 'balance_date', 'warehouse_id', 'counter_account', 'status', 'stats'])]
class OpeningBalanceImport extends Model
{
    protected $attributes = [
        'status' => 'uploaded',
        'counter_account' => '3900',
    ];

    /** @return BelongsTo<Warehouse, $this> */
    public function warehouse(): BelongsTo
    {
        return $this->belongsTo(Warehouse::class);
    }

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'document_id');
    }

    /** @return HasMany<OpeningBalanceImportRow, $this> */
    public function rows(): HasMany
    {
        return $this->hasMany(OpeningBalanceImportRow::class, 'import_id')->orderBy('row_no');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'balance_date' => 'date',
            'warehouse_id' => 'integer',
            'status' => OpeningBalanceStatus::class,
            'stats' => 'array',
            'created_by' => 'integer',
            'document_id' => 'integer',
        ];
    }
}
