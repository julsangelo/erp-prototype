<?php

namespace App\Inventory\Events;

use App\Models\StockDocument;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A stock document reached status posted: PostingService::post / approve, or receive (second leg of a two-step
 * transfer). The first leg of a two-step transfer (in transit) and reversal documents do not fire it; reversals
 * fire StockDocumentReversed instead.
 *
 * Dispatched synchronously INSIDE the posting transaction, after the stock moves, balances, valuations and
 * journal entries are written. Listeners may update their own tables in the same transaction; an exception
 * thrown by a listener rolls the whole post back (nothing is posted, the idempotency key stays unused).
 * Listeners must therefore be synchronous (not ShouldQueue) and must not commit or open their own connection.
 * The event does not fire again when a request is replayed with the same idempotency key.
 */
final class StockDocumentPosted
{
    use Dispatchable;

    public function __construct(public readonly StockDocument $document) {}
}
