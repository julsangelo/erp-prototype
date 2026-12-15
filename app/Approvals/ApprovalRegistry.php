<?php

namespace App\Approvals;

use App\Models\ApprovalStep;
use App\Models\LeaveRequest;
use App\Models\PurchaseOrder;
use App\Models\PurchaseRequest;
use App\Models\ReceiptApproval;
use App\Models\VendorReturn;
use App\Purchasing\Enums\ApprovalDocumentType;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Maps an approval document type to the Eloquent model that implements Approvable,
 * so an approval step can be turned back into its document.
 */
#[Singleton]
class ApprovalRegistry
{
    /**
     * Document types known to the application. Add a row when a module ships an
     * Approvable document, e.g. `ApprovalDocumentType::PurchaseOrder->value => PurchaseOrder::class`.
     *
     * @var array<string, class-string<Model&Approvable>>
     */
    private const array DEFAULTS = [
        'purchase_request' => PurchaseRequest::class,
        'purchase_order' => PurchaseOrder::class,
        'vendor_return' => VendorReturn::class,
        'over_receipt' => ReceiptApproval::class,
        'leave_request' => LeaveRequest::class,
    ];

    /** @var array<string, class-string<Model&Approvable>> */
    private array $models = self::DEFAULTS;

    /**
     * @param  class-string  $model  an Eloquent model class that implements Approvable
     */
    public function register(ApprovalDocumentType $type, string $model): void
    {
        if (! is_subclass_of($model, Model::class) || ! is_subclass_of($model, Approvable::class)) {
            throw new InvalidArgumentException("{$model} must be an Eloquent model that implements Approvable.");
        }

        $this->models[$type->value] = $model;
    }

    public function has(ApprovalDocumentType $type): bool
    {
        return array_key_exists($type->value, $this->models);
    }

    /** @return list<ApprovalDocumentType> */
    public function types(): array
    {
        return array_values(array_filter(
            ApprovalDocumentType::cases(),
            fn (ApprovalDocumentType $type): bool => $this->has($type),
        ));
    }

    /**
     * The document an approval step belongs to; null when the type is not registered or the document is gone.
     */
    public function resolve(ApprovalStep $step): ?Approvable
    {
        return $this->find($step->document_type, $step->document_id);
    }

    public function find(ApprovalDocumentType $type, int $id): ?Approvable
    {
        $model = $this->models[$type->value] ?? null;

        if ($model === null) {
            return null;
        }

        return $model::query()->find($id);
    }

    /**
     * Load many documents of one type at once.
     *
     * @param  list<int>  $ids
     * @return array<int, Approvable> keyed by document id
     */
    public function findMany(ApprovalDocumentType $type, array $ids): array
    {
        $model = $this->models[$type->value] ?? null;

        if ($model === null || $ids === []) {
            return [];
        }

        $documents = [];

        foreach ($model::query()->whereKey($ids)->get() as $document) {
            $documents[$document->approvalDocumentId()] = $document;
        }

        return $documents;
    }
}
