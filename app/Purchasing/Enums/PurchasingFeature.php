<?php

namespace App\Purchasing\Enums;

enum PurchasingFeature: string
{
    case StockLines = 'stock_lines';
    case Rfq = 'rfq';
    case BlanketAgreements = 'blanket_agreements';
    case Dropship = 'dropship';
    case Subcontracting = 'subcontracting';
    case ImportsLandedCost = 'imports_landed_cost';
    case MultiCurrency = 'multi_currency';
    case ApprovalMatrix = 'approval_matrix';
    case SupplierPriceLists = 'supplier_price_lists';
    case VendorReturns = 'vendor_returns';

    /**
     * Every feature keyed by its value, true when it is in the enabled list.
     *
     * @param  list<self>  $enabled
     * @return array<string, bool>
     */
    public static function map(array $enabled): array
    {
        $map = [];

        foreach (self::cases() as $feature) {
            $map[$feature->value] = in_array($feature, $enabled, true);
        }

        return $map;
    }

    public function label(): string
    {
        return match ($this) {
            self::StockLines => 'Stock lines',
            self::Rfq => 'Quotations (RFQ) and comparison',
            self::BlanketAgreements => 'Blanket agreements, call-offs',
            self::Dropship => 'Drop-ship to customers',
            self::Subcontracting => 'Subcontracting',
            self::ImportsLandedCost => 'Imports and landed cost',
            self::MultiCurrency => 'Multi-currency',
            self::ApprovalMatrix => 'Approval matrix',
            self::SupplierPriceLists => 'Supplier price lists',
            self::VendorReturns => 'Returns to vendor, debit memos',
        };
    }

    public function help(): string
    {
        return match ($this) {
            self::StockLines => 'Receipt moves stock',
            self::Rfq => 'Ask several suppliers, compare replies side by side',
            self::BlanketAgreements => 'One price for the year, released in call-offs',
            self::Dropship => 'Supplier delivers straight to the customer',
            self::Subcontracting => 'Send components to a subcontractor before receipt',
            self::ImportsLandedCost => 'Freight, duties and brokerage added to the receipt cost',
            self::MultiCurrency => 'Foreign-currency POs with a rate locked at receipt',
            self::ApprovalMatrix => 'Approvers by amount and department; requester can never approve',
            self::SupplierPriceLists => 'Price lists fill the PO unit price',
            self::VendorReturns => 'Return goods and settle by debit memo',
        };
    }
}
