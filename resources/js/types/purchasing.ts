export type PurchasingFeatureKey =
    | 'stock_lines'
    | 'rfq'
    | 'blanket_agreements'
    | 'dropship'
    | 'subcontracting'
    | 'imports_landed_cost'
    | 'multi_currency'
    | 'approval_matrix'
    | 'supplier_price_lists'
    | 'vendor_returns';

export type PurchasingShared = {
    features: Record<PurchasingFeatureKey, boolean>;
    profile: string;
    profile_label: string;
};
