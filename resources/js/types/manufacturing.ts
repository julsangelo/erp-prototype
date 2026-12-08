import type { StatusTone } from '@/components/status-badge';

// Display strings arrive preformatted; cost fields are null without inventory.costs.view.

export const bomStatusTones: Record<string, StatusTone> = {
    draft: 'draft',
    active: 'success',
    archived: 'muted',
};

export const orderStatusTones: Record<string, StatusTone> = {
    draft: 'draft',
    released: 'success',
    in_progress: 'info',
    completed: 'warning',
    closed: 'muted',
    cancelled: 'muted',
};

// ------------------------------------------------------------------- BOMs

export type BomListRow = {
    id: number;
    code: string;
    item: string;
    sku: string;
    version: number;
    status: string;
    status_label: string;
    output: string;
    components: number;
    effective_from: string | null;
    cost_per_unit: string | null;
};

export type BomLineRow = {
    id: number;
    component_item_id: number;
    sku: string;
    name: string;
    class_label: string;
    qty: string;
    uom_id: number;
    uom_symbol: string;
    scrap_pct: string;
    consumption: 'manual' | 'backflush';
    consumption_label: string;
    is_phantom: boolean;
    unit_cost: string | null;
    sub_assembly: { id: number; code: string; version: number } | null;
    children: {
        sku: string;
        name: string;
        class_label: string;
        qty: string;
        scrap_pct: string;
        consumption_label: string;
    }[];
};

export type BomDetail = {
    id: number;
    code: string;
    item: { id: number; sku: string; name: string };
    version: number;
    status: string;
    status_label: string;
    output_qty: string;
    output_uom_id: number;
    output_label: string;
    effective_from: string | null;
    effective_label: string | null;
    notes: string | null;
    change_note: string | null;
    lines: BomLineRow[];
    operations: {
        id: number;
        work_center_id: number;
        code: string;
        name: string;
        hours_per_batch: string;
    }[];
    outputs: {
        id: number;
        item_id: number;
        sku: string;
        name: string;
        qty: string;
        uom_id: number;
        uom_symbol: string;
        cost_share_nrv: string | null;
    }[];
};

export type BomRollUp = {
    materials: string;
    labour: string;
    overhead: string;
    byproducts: string;
    total: string;
    per_unit: string;
    labour_hours: string;
    uom: string;
};

export type BomOptions = {
    items: {
        id: number;
        sku: string;
        name: string;
        base_uom_id: number;
        uom_category_id: number | null;
    }[];
    uoms: { id: number; symbol: string; category_id: number }[];
    workCenters: { id: number; code: string; name: string }[];
    consumptions: { value: string; label: string }[];
};

// ------------------------------------------------------- production orders

export type OrderListRow = {
    id: number;
    number: string;
    item: string;
    qty: string;
    due: string;
    planned_date: string;
    status: string;
    status_label: string;
    order_type: 'in_house' | 'subcontract';
    order_type_label: string;
    note: string;
    note_tone: StatusTone;
    short: boolean;
};

export type OrderSubcontract = {
    consume_location: string;
    purchase_order_line_id: number | null;
    at_subcontractor: { sku: string; item: string; qty: string; uom: string }[];
};

export type OrderDetail = {
    id: number;
    number: string;
    status: string;
    status_label: string;
    order_type: 'in_house' | 'subcontract';
    order_type_label: string;
    subcontract: OrderSubcontract | null;
    item: {
        id: number;
        sku: string;
        name: string;
        lot_tracked: boolean;
        has_expiry: boolean;
    };
    uom: string;
    planned_qty: string;
    produced_qty: string;
    scrapped_qty: string;
    remaining_qty: string;
    planned_date: string;
    bom: { id: number; label: string; snapshot: boolean };
    parent: { id: number; number: string } | null;
    source_location: string;
    output_location: string;
    output_location_id: number;
    created_at: string | null;
    released_at: string | null;
    closed_at: string | null;
    created_by: string;
    notes: string | null;
    variance: string | null;
};

export type OrderMaterial = {
    id: number;
    item: string;
    sku: string;
    uom: string;
    consumption: 'manual' | 'backflush';
    consumption_label: string;
    required: string;
    reserved: string;
    issued: string;
    returned: string;
    returnable: string;
    to_issue: string;
    open_to_return: string | null;
    status_label: string;
    status_tone: StatusTone;
    child_order: { id: number; number: string; status_label: string } | null;
};

export type OrderOperation = {
    id: number;
    work_center: string;
    work_center_name: string;
    planned_hours: string;
    actual_hours: string;
    applied_cost: string | null;
    has_actual: boolean;
};

export type OrderOutput = {
    id: number;
    posted_at: string | null;
    good_qty: string;
    scrap_qty: string;
    scrap_kind: string;
    lot: string | null;
    qc_hold: boolean;
    document: { id: number; number: string } | null;
    value: string | null;
    by: string;
};

export type OrderCost = {
    planned: {
        materials: string;
        labour: string;
        overhead: string;
        external: string;
        total: string;
        unit_cost: string;
    };
    actual: {
        materials: string;
        labour: string;
        overhead: string;
        external: string;
        total: string;
        output: string;
        wip: string;
    };
};

export type OrderOptions = {
    items: {
        id: number;
        sku: string;
        name: string;
        uom: string;
        bom: string;
    }[];
    locations: { id: number; label: string }[];
};

// ------------------------------------------------------------ work centers

export type WorkCenterRow = {
    id: number;
    code: string;
    name: string;
    cost_per_hour: string | null;
    overhead_per_hour: string | null;
    cost_display: string | null;
    overhead_display: string | null;
    capacity_hours_per_day: string;
    efficiency_pct: string;
    status: string;
    load_pct: number;
    bottleneck: boolean;
    load_hours: string;
    days: { label: string; hours: string; pct: number; over: boolean }[];
    used_by: { bom_id: number; label: string; hours: string }[];
};
