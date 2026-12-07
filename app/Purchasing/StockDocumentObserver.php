<?php

namespace App\Purchasing;

use App\Inventory\Enums\DocumentStatus;
use App\Models\StockDocument;

/**
 * Temporary adapter until Inventory fires StockDocumentPosted / StockDocumentReversed: forwards posting
 * and reversal of stock documents to ReceiptPostingHandler. Delete this file (and its registration in
 * PurchasingServiceProvider) once those events exist.
 */
class StockDocumentObserver
{
    public function __construct(private readonly ReceiptPostingHandler $handler) {}

    public function updated(StockDocument $document): void
    {
        if ($document->wasChanged('status') && $document->status === DocumentStatus::Posted) {
            $this->handler->handlePosted($document);
        }

        // The original gets the link to its reversal once the reversal and its lines are saved.
        if ($document->wasChanged('reversed_by_id') && $document->reversed_by_id !== null) {
            $reversal = StockDocument::query()->find($document->reversed_by_id);

            if ($reversal !== null) {
                $this->handler->handleReversed($reversal, $document);
            }
        }
    }
}
