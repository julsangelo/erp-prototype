<?php

namespace App\Inventory\Listeners;

use App\Inventory\Events\StockDocumentPosted;
use App\Inventory\Recost\RecostService;
use App\Models\User;

class QueueBackdatedRecost
{
    public function __construct(private readonly RecostService $recost) {}

    public function posted(StockDocumentPosted $event): void
    {
        $document = $event->document;
        $maker = $document->posted_by === null ? null : User::query()->find($document->posted_by);

        if ($maker !== null) {
            $this->recost->queueBackdated($document, $maker);
        }
    }
}
