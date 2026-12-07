<?php

namespace App\Purchasing\Enums;

enum ApprovalDocumentType: string
{
    case PurchaseRequest = 'purchase_request';
    case PurchaseOrder = 'purchase_order';
    case VendorReturn = 'vendor_return';
    case Adjustment = 'adjustment';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase request',
            self::PurchaseOrder => 'Purchase order',
            self::VendorReturn => 'Return to vendor',
            self::Adjustment => 'Stock adjustment',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase requests',
            self::PurchaseOrder => 'Purchase orders',
            self::VendorReturn => 'Returns',
            self::Adjustment => 'Adjustments',
        };
    }

    /**
     * The permission a user needs to act on an approval step of this document type.
     */
    public function approvePermission(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'purchasing.requests.approve',
            self::PurchaseOrder => 'purchasing.orders.approve',
            self::VendorReturn => 'purchasing.returns.manage',
            self::Adjustment => 'inventory.adjustments.approve',
        };
    }

    /**
     * Document types whose approval path is set in the Purchasing approval matrix.
     *
     * @return list<self>
     */
    public static function matrixTypes(): array
    {
        return [self::PurchaseRequest, self::PurchaseOrder];
    }
}
