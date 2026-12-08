<?php

namespace App\Policies;

use App\Inventory\Enums\DocumentType;
use App\Models\ProductionOrder;
use App\Models\StockDocument;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Permission checks only; status rules live in DocumentService/PostingService (they answer 422, not 403),
 * so a repeated request with the same idempotency key still gets its original result.
 */
class StockDocumentPolicy
{
    public function viewAny(User $actor): bool
    {
        return $actor->hasPermission('inventory.items.view');
    }

    public function view(User $actor, StockDocument $document): bool
    {
        return $this->viewAny($actor);
    }

    public function create(User $actor): bool
    {
        return $actor->hasPermission('inventory.documents.create');
    }

    public function update(User $actor, StockDocument $document): bool
    {
        return $this->create($actor);
    }

    public function submit(User $actor, StockDocument $document): bool
    {
        return $this->create($actor);
    }

    public function post(User $actor, StockDocument $document): bool
    {
        return $actor->hasPermission('inventory.documents.post');
    }

    public function receive(User $actor, StockDocument $document): bool
    {
        return $this->post($actor, $document);
    }

    /** Production documents are corrected on the production order (return, re-issue), never reversed on their own. */
    public function reverse(User $actor, StockDocument $document): bool
    {
        if (in_array($document->doc_type, [DocumentType::ProductionIssue, DocumentType::ProductionReturn, DocumentType::ProductionOutput], true)) {
            return false;
        }

        // Subcontract send / return / write-off documents belong to their order (reservations and the components at
        // the subcontractor follow them): corrected there with a return or a write-off, never reversed on their own.
        if (in_array($document->doc_type, [DocumentType::Transfer, DocumentType::Scrap], true)
            && $document->source_type === (new ProductionOrder)->getMorphClass()) {
            return false;
        }

        return $this->post($actor, $document);
    }

    public function approve(User $actor, StockDocument $document): Response
    {
        if (! $actor->hasPermission($document->doc_type->approvalPermission())) {
            return Response::deny('You do not have permission to approve this document.');
        }

        if ($document->created_by === $actor->id) {
            return Response::deny('The person who created this document cannot approve it.');
        }

        if ($document->wasPreparedBy($actor)) {
            return Response::deny('You edited or submitted this document, so someone else must approve it.');
        }

        return Response::allow();
    }

    public function cancel(User $actor, StockDocument $document): bool
    {
        return $this->create($actor)
            && ($document->created_by === $actor->id || $actor->hasPermission('inventory.documents.post'));
    }
}
