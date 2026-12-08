<?php

namespace App\Models;

use App\Inventory\Enums\PostingAction;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $idempotency_key
 * @property int|null $stock_document_id
 * @property PostingAction $action
 * @property int|null $result_document_id
 * @property string|null $source_type
 * @property int|null $source_id
 * @property array<string, mixed>|null $result
 * @property int|null $user_id
 * @property CarbonInterface|null $created_at
 * @property-read StockDocument|null $resultDocument
 */
class PostingRequest extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /** @return BelongsTo<StockDocument, $this> */
    public function resultDocument(): BelongsTo
    {
        return $this->belongsTo(StockDocument::class, 'result_document_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'stock_document_id' => 'integer',
            'action' => PostingAction::class,
            'result_document_id' => 'integer',
            'source_id' => 'integer',
            'result' => 'array',
            'user_id' => 'integer',
        ];
    }
}
