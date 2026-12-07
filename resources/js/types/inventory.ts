export type FeatureKey =
    | 'multi_warehouse'
    | 'bins'
    | 'two_step_transfers'
    | 'lots'
    | 'expiry'
    | 'serials'
    | 'quality_hold'
    | 'multi_uom'
    | 'variants'
    | 'manufacturing'
    | 'adjustment_approval'
    | 'negative_stock';

export type InventoryShared = {
    profile: string;
    profile_label: string;
};
