<?php

namespace Tests\Support;

use App\Approvals\ApprovalRegistry;
use App\Models\User;
use App\Purchasing\Enums\ApprovalDocumentType;

trait UsesFakeApprovalDocuments
{
    /**
     * Create the fake documents table and register the fake model for the given types.
     *
     * @param  list<ApprovalDocumentType>  $types
     */
    protected function registerFakeApprovalDocuments(array $types = [ApprovalDocumentType::PurchaseOrder, ApprovalDocumentType::PurchaseRequest]): void
    {
        FakeApprovalDocument::createTable();

        foreach ($types as $type) {
            app(ApprovalRegistry::class)->register($type, FakeApprovalDocument::class);
        }
    }

    /** @param array<string, mixed> $attributes */
    protected function fakeDocument(string $amount, ?User $creator = null, array $attributes = []): FakeApprovalDocument
    {
        return FakeApprovalDocument::query()->create([
            'amount' => $amount,
            'created_by' => ($creator ?? User::factory()->withRole('buyer')->create())->id,
            ...$attributes,
        ]);
    }
}
