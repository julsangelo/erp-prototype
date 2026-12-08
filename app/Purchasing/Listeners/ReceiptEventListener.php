<?php

namespace App\Purchasing\Listeners;

use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Events\StockDocumentReversed;
use App\Purchasing\ReceiptPostingHandler;

/**
 * Keeps purchase order received qty in step with Inventory postings. Synchronous on purpose: the events fire
 * inside the posting transaction, and an exception here rolls the post or reversal back.
 */
class ReceiptEventListener
{
    public function __construct(private readonly ReceiptPostingHandler $handler) {}

    public function posted(StockDocumentPosted $event): void
    {
        $this->handler->handlePosted($event->document);
    }

    public function reversed(StockDocumentReversed $event): void
    {
        $this->handler->handleReversed($event->document, $event->original);
    }
}
