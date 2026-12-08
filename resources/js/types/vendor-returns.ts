import type { Paginator } from '@/types/inventory';
import type { StatusTab } from '@/types/supplier-invoices';

export type VendorReturnStatus =
    | 'draft'
    | 'for_approval'
    | 'approved'
    | 'shipped'
    | 'settled'
    | 'cancelled';

export type ReturnSettlementKey = 'debit_memo' | 'replacement' | 'refund';

export type VendorReturnRow = {
    id: number;
    number: string;
    supplier: string | null;
    order: { id: number; number: string } | null;
    settlement_label: string;
    status: VendorReturnStatus;
    status_label: string;
    total: string | null;
    created_at: string | null;
};

export type VendorReturnIndexProps = {
    status: string;
    statusTabs: StatusTab[];
    canViewPrices: boolean;
    returns: Paginator<VendorReturnRow>;
};

export type ReturnableLine = {
    id: number;
    receipt: string;
    received_on: string | null;
    item: string;
    lot_no: string | null;
    unit: string;
    received: string;
    available: string;
    unit_cost: string | null;
    location_id: number | null;
};

export type VendorReturnCreateProps = {
    order: {
        id: number;
        number: string;
        supplier: string | null;
        status_label: string;
    };
    lines: ReturnableLine[];
    dropship?: boolean;
    locations: { id: number; label: string }[];
    reasonCodes: { id: number; label: string }[];
    settlements: {
        value: ReturnSettlementKey;
        label: string;
        help: string;
        allowed: boolean;
    }[];
    can: { view_prices: boolean };
};

export type VendorReturnShowProps = {
    return: VendorReturnRow & {
        settlement: ReturnSettlementKey;
        settlement_help: string;
        reason: string;
        created_by: string | null;
        submitted_at: string | null;
        approved_at: string | null;
        shipped_at: string | null;
        settled_at: string | null;
        cancelled_at: string | null;
        cancel_reason: string | null;
        document: { id: number; number: string } | null;
        lines: {
            id: number;
            item: string;
            lot_no: string | null;
            from: string;
            qty: string;
            unit: string;
            unit_cost: string | null;
            amount: string | null;
            reason: string | null;
        }[];
    };
    totals: { net: string; vat: string; total: string } | null;
    debitMemos: {
        id: number;
        number: string;
        status_label: string;
        total: string | null;
    }[];
    stages: { label: string; state: 'done' | 'current' | 'todo' }[];
    approval: {
        step: number;
        role_name: string | null;
        approver_name: string | null;
        status_label: string;
        acted_at: string | null;
        comment: string | null;
    }[];
    can: {
        submit: boolean;
        ship: boolean;
        cancel: boolean;
        mark_refunded: boolean;
    };
};

export type OrderReturns = {
    enabled: boolean;
    can_create: boolean;
    items: {
        id: number;
        number: string;
        status: VendorReturnStatus;
        status_label: string;
        settlement_label: string;
    }[];
};
