<?php

namespace App\Inventory\Events;

use App\Models\StockDocument;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A posted stock document was reversed by PostingService::reverse. `$document` is the new reversal document
 * (status posted, reversal_of_id = original), `$original` the document it reverses (reversed_by_id set).
 *
 * Dispatched synchronously INSIDE the reversal transaction, after the mirrored moves and journal entries are
 * written. Listeners may update their own tables in the same transaction; an exception thrown by a listener
 * rolls the whole reversal back. Listeners must therefore be synchronous (not ShouldQueue). The event does not
 * fire again when a request is replayed with the same idempotency key.
 */
final class StockDocumentReversed
{
    use Dispatchable;

    public function __construct(
        public readonly StockDocument $document,
        public readonly StockDocument $original,
    ) {}
}
