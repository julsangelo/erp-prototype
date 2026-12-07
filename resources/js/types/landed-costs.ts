import type { Paginator } from '@/types/inventory';
import type { StatusTab } from '@/types/supplier-invoices';

export type LandedCostStatus = 'draft' | 'posted' | 'cancelled';
export type LandedCostKind = 'import' | 'local';

export type LandedCostRow = {
    id: number;
    number: string;
    kind: LandedCostKind;
    reference: string | null;
    split_label: string;
    status: LandedCostStatus;
    status_label: string;
    posting_date: string;
    total_cost: string | null;
    total_input_vat: string | null;
};

export type LandedCostIndexProps = {
    kind: LandedCostKind;
    kindTabs: { value: LandedCostKind; label: string; count: number }[];
    status: string;
    statusTabs: StatusTab[];
    canViewPrices: boolean;
    canCreate: boolean;
    landedCosts: Paginator<LandedCostRow>;
};

export type OrderRef = {
    id: number;
    number: string;
    supplier: string | null;
    currency: string;
};

export type Candidate = {
    id: number;
    receipt: string;
    received_on: string | null;
    order: OrderRef | null;
    item: string;
    unit: string;
    qty: string | null;
    value: string | null;
};

export type FormLine = {
    stock_document_line_id: number;
    basis_weight: string | null;
    basis_volume: string | null;
};

export type FormCharge = {
    charge_type: string;
    supplier_id: number | null;
    description: string | null;
    currency: string;
    fx_rate: string | null;
    amount: string | null;
    treatment: string;
};

export type LandedCostFormProps = {
    landedCost: {
        id: number;
        number: string;
        kind: LandedCostKind;
        split_method: string;
        posting_date: string;
        reference: string | null;
        notes: string | null;
        lines: FormLine[];
        charges: FormCharge[];
    } | null;
    kind: LandedCostKind;
    orderId: number | null;
    today: string;
    candidates: Candidate[];
    suppliers: { id: number; name: string; currency: string }[];
    chargeTypes: { value: string; label: string }[];
    splitMethods: { value: string; label: string }[];
    multiCurrency: boolean;
};

export type Placement = {
    on_hand: string;
    wip: string;
    cogs: string;
    other: string;
    old_unit_cost: string;
    new_unit_cost: string;
    on_hand_qty: string | null;
    consumed_qty: string | null;
};

export type LandedCostShowProps = {
    landedCost: {
        id: number;
        number: string;
        kind: LandedCostKind;
        kind_label: string;
        status: LandedCostStatus;
        status_label: string;
        split_method: string;
        split_label: string;
        posting_date: string;
        reference: string | null;
        notes: string | null;
        posted_at: string | null;
        cancelled_at: string | null;
        cancel_reason: string | null;
    };
    lines: {
        id: number;
        receipt: string;
        order: OrderRef | null;
        item: string;
        unit: string;
        qty: string | null;
        basis_value: string | null;
        basis_weight: string | null;
        basis_volume: string | null;
        share_pct: string;
        allocated: string | null;
        where: Placement | null;
    }[];
    charges: {
        id: number;
        type_label: string;
        description: string | null;
        supplier: string | null;
        currency: string;
        fx_rate: string | null;
        amount: string | null;
        amount_php: string | null;
        treatment: string;
        treatment_label: string;
    }[];
    totals: {
        goods: string | null;
        cost: string | null;
        input_vat: string | null;
        landed: string | null;
    };
    previewVisible: boolean;
    can: {
        view_prices: boolean;
        view_costs: boolean;
        edit: boolean;
        cancel: boolean;
        post: boolean;
    };
    warnings: string[];
    sod_blocked: boolean;
    accounts: { credit: string; input_vat: string };
};

export type OrderLandedCosts = {
    enabled: boolean;
    items: {
        id: number;
        number: string;
        kind_label: string;
        status: LandedCostStatus;
        status_label: string;
    }[];
};
