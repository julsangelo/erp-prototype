<?php

namespace App\Models;

use App\Inventory\Enums\JournalStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $company_id
 * @property int|null $stock_document_id
 * @property int|null $stock_move_id
 * @property int|null $production_order_id
 * @property CarbonInterface $entry_date
 * @property string $debit_account
 * @property string $credit_account
 * @property string $amount
 * @property string|null $memo
 * @property JournalStatus $status
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read StockDocument|null $document
 */
class InventoryJournalEntry extends Model
{
    protected $guarded = ['id'];

    /** @return BelongsTo<StockDocument, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'stock_document_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'company_id' => 'integer',
            'stock_document_id' => 'integer',
            'stock_move_id' => 'integer',
            'production_order_id' => 'integer',
            'entry_date' => 'date',
            'amount' => 'decimal:4',
            'status' => JournalStatus::class,
        ];
    }
}
