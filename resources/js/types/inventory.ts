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

/** Preformatted display string; null means hidden by permission. */
export type Display = string | null;

export type Paginator<T> = {
    data: T[];
    per_page?: number;
    links?: { url: string | null; label: string; active: boolean }[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
};

export type Option = { value: string; label: string };
export type IdOption = { id: number; name: string };
export type UomOption = { id: number; name: string; symbol: string };

// ---------------------------------------------------------------- overview

export type Overview = {
    kpis: {
        inventory_value: Display;
        value_by_class: { label: string; value: string }[] | null;
        below_reorder_count: number;
        expiring_lots_count: number;
        expiring_value: Display;
        awaiting_approval_count: number;
    };
    belowReorder: {
        id: number;
        sku: string;
        name: string;
        on_hand: string;
        min_qty: string;
        suggested: string;
        uom: string;
    }[];
    expiring?: {
        lot_no: string;
        item: string;
        expiry_date: string;
        days_left: number;
        qty: string;
        uom: string;
    }[];
    recentMoves: {
        posted_at: string;
        document_number: string;
        document_id: number;
        type_label: string;
        item: string;
        route: string;
        qty: string;
        by: string;
    }[];
};

// ------------------------------------------------------------------- items

export type ItemFilters = {
    search: string;
    class: string;
    per_page: number;
    page: number;
};

export type ItemRow = {
    id: number;
    sku: string;
    name: string;
    category: string | null;
    item_class_label: string;
    base_uom: string;
    tracking_label: string;
    costing_label: string;
    on_hand: string;
    available: string;
    status: string;
    family: { id: number; name: string } | null;
    variant_label: string | null;
};

export type ItemEditable = {
    id: number;
    sku: string;
    name: string;
    description: string | null;
    type: string;
    item_class: string;
    category_id: number | null;
    base_uom_id: number | null;
    purchase_uom_id: number | null;
    sales_uom_id: number | null;
    tracking: string;
    has_expiry: boolean;
    shelf_life_days: number | null;
    expiry_alert_days: number | null;
    removal_strategy: string;
    costing_method: string;
    standard_cost: string | null;
    is_purchasable: boolean;
    is_sellable: boolean;
    is_manufactured: boolean;
    qc_required: boolean;
    barcode: string | null;
    status: string;
    locks: { base_uom: boolean; costing: boolean; tracking: boolean };
};

export type StockCardRow = {
    date: string;
    document_number: string;
    document_id: number;
    lot: string | null;
    location: string;
    in: string | null;
    out: string | null;
    balance: string;
    unit_cost: Display;
    is_reversal: boolean;
};

export type ItemShow = {
    item: ItemEditable | null;
    options: {
        categories: IdOption[];
        uoms: UomOption[];
        itemTypes: Option[];
        itemClasses: Option[];
        trackings: Option[];
        costingMethods: Option[];
        removalStrategies: Option[];
    };
    onHandByLocation: { location: string; qty: string }[];
    totals: {
        on_hand: string;
        reserved: string;
        available: string;
        uom: string;
    } | null;
    valuation: { average_cost: string; stock_value: string } | null;
    reorderRule: {
        warehouse?: string | null;
        min_qty: string;
        max_qty: string;
        multiple?: string | null;
        safety_stock?: string | null;
        replenish_by: string;
    } | null;
    stockCard: {
        opening: { date: string; balance: string; unit_cost: Display };
        rows: StockCardRow[];
    } | null;
    bom: {
        id: number;
        code: string;
        version: number;
        output_qty: string;
        uom: string;
    } | null;
    family: {
        id: number;
        code: string;
        name: string;
        variant_label: string | null;
    } | null;
};

// ------------------------------------------------------------------- stock

export type StockFilters = {
    warehouse?: string | number | null;
    item_class?: string;
    status?: string;
    search?: string;
    view?: string;
    page?: number;
    per_page?: number;
};

export type StockRow = {
    item: string;
    sku: string;
    location: string;
    lot: string | null;
    expiry: string | null;
    status: string | null;
    uom?: string;
    on_hand: string;
    reserved: string;
    available: string;
    value: Display;
};

// --------------------------------------------------------------- documents

export type DocumentStatus =
    | 'draft'
    | 'for_approval'
    | 'in_transit'
    | 'posted'
    | 'cancelled';

export type DocumentFilters = {
    type?: string;
    status?: string;
    search?: string;
    warehouse?: string | number | null;
    from?: string;
    to?: string;
    page?: number;
    per_page?: number;
};

export type DocumentRow = {
    id: number;
    number: string;
    type_label: string;
    posting_date: string;
    route: string;
    line_count: number;
    value: Display;
    created_by: string;
    status: DocumentStatus;
    partner_name?: string | null;
};

export type DocumentLine = {
    id?: number;
    item_id: number;
    item_label: string;
    qty: string;
    uom_id: number;
    uom_symbol: string;
    qty_base: string;
    base_uom_symbol: string;
    direction: 'gain' | 'loss' | null;
    from_location_id: number | null;
    to_location_id: number | null;
    lot_id: number | null;
    lot_no: string | null;
    expiry_date: string | null;
    serial_no: string | null;
    /** Raw editable value, per line unit; null without inventory.costs.view. */
    unit_cost: Display;
    /** Item cost per base unit that posting will use for a blank inbound cost (unposted, costs.view only). */
    estimated_unit_cost?: Display;
    amount: Display;
};

export type StockDocument = {
    id: number;
    number: string;
    doc_type: string;
    status: DocumentStatus;
    posting_date: string;
    reference: string | null;
    partner_name: string | null;
    reason_code_id: number | null;
    from_location_id: number | null;
    to_location_id: number | null;
    notes?: string | null;
    created_by_name: string;
    created_at: string;
    reversal_of: { id: number; number: string } | null;
    reversed_by: { id: number; number: string } | null;
    lines: DocumentLine[];
    total: Display;
};

export type DocumentItemOption = {
    id: number;
    sku: string;
    name: string;
    base_uom_id: number;
    tracking: string;
    has_expiry: boolean;
    uoms: { id: number; symbol: string; factor: string }[];
};

export type DocumentShow = {
    document: StockDocument | null;
    type?: string;
    types: { value: string; label: string; needs_approval: boolean }[];
    options: {
        items: DocumentItemOption[];
        locations: { id: number; label: string; type: string }[];
        reasonCodes: {
            id: number;
            code?: string;
            name: string;
            affects?: string;
        }[];
        lots: {
            id: number;
            item_id: number;
            lot_no: string;
            expiry_date: string | null;
            status: string;
        }[];
    };
    journalPreview: { debit: string; credit: string; amount: string } | null;
    checks: { ok: boolean; message: string; warning?: boolean }[];
    activity: { at: string; user: string; description: string }[];
    can: {
        update: boolean;
        submit: boolean;
        approve: boolean;
        post: boolean;
        cancel: boolean;
        reverse: boolean;
        receive: boolean;
    };
    idempotencyKey: string;
    frozenUntil: string | null;
};

// --------------------------------------------------------------- movements

export type MovementRow = {
    posted_at: string;
    document_number: string;
    document_id: number;
    type_label: string;
    item: string;
    sku: string;
    lot: string | null;
    from: string;
    to: string;
    qty: string;
    unit_cost: Display;
    total_cost: Display;
    by: string;
    is_reversal: boolean;
};

// ---------------------------------------------------------------- variants

export type FamilyRow = {
    id: number;
    code: string;
    name: string;
    category: string | null;
    variants_count: number;
    attributes: string[];
    status: string;
};

export type FamilyOptions = {
    categories: { id: number; name: string }[];
    uoms: { id: number; symbol: string; name: string }[];
    itemClasses: Option[];
    trackings: Option[];
    removalStrategies: Option[];
};

export type FamilyDetail = {
    id: number;
    code: string;
    name: string;
    item_class: string;
    item_class_label: string;
    category_id: number | null;
    category: string | null;
    base_uom_id: number;
    base_uom: string;
    tracking: string;
    tracking_label: string;
    removal_strategy: string;
    removal_label: string;
    status: string;
};

export type FamilyAttribute = {
    id: number;
    name: string;
    values: { id: number; value: string; code: string }[];
};

export type FamilyMatrix = {
    attributes: FamilyAttribute[];
    rows: { id: number; label: string }[];
    columns: { label: string }[];
    cells: { ids: number[]; exists: boolean }[][];
};

export type FamilyVariant = {
    id: number;
    sku: string;
    name: string;
    label: string;
    /** Value text keyed by `a<attribute id>`. */
    values: Record<string, string>;
    barcode: string | null;
    bom: { id: number; code: string; version: number } | null;
    standard_cost: string | null;
    on_hand: string;
    base_uom: string;
    status: string;
};
