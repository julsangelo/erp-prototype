<?php

namespace App\Purchasing\Enums;

enum ApprovalDocumentType: string
{
    case PurchaseRequest = 'purchase_request';
    case PurchaseOrder = 'purchase_order';
    case VendorReturn = 'vendor_return';
    case Adjustment = 'adjustment';
    case OverReceipt = 'over_receipt';
    case LeaveRequest = 'leave_request';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase request',
            self::PurchaseOrder => 'Purchase order',
            self::VendorReturn => 'Return to vendor',
            self::Adjustment => 'Stock adjustment',
            self::OverReceipt => 'Over-receipt',
            self::LeaveRequest => 'Leave request',
        };
    }

    public function pluralLabel(): string
    {
        return match ($this) {
            self::PurchaseRequest => 'Purchase requests',
            self::PurchaseOrder => 'Purchase orders',
            self::VendorReturn => 'Returns',
            self::Adjustment => 'Adjustments',
            self::OverReceipt => 'Over-receipts',
            self::LeaveRequest => 'Leave requests',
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
            self::OverReceipt => 'purchasing.orders.approve',
            self::LeaveRequest => 'hr.leave.approve',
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
