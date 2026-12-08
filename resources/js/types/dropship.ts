import type { Paginator } from '@/types/inventory';

export type DropshipDeliveryItem = {
    item: string;
    qty: string;
    unit: string;
    lot_no: string | null;
};

/** A confirmed supplier delivery to the customer. Amounts are null without purchasing.prices.view. */
export type DropshipConfirmationRow = {
    id: number;
    document: {
        id: number;
        number: string;
        status_label: string;
        reversed: boolean;
    } | null;
    delivered_on: string;
    received_by_name: string;
    supplier_dr_no: string;
    has_photo: boolean;
    items: DropshipDeliveryItem[];
    amount: string | null;
    returned: string | null;
    clearing: string | null;
    billed: { at: string; by: string | null; reference: string | null } | null;
    confirmed_by: string | null;
};

export type DropshipOrderPart = {
    can_confirm: boolean;
    confirmations: DropshipConfirmationRow[];
};

export type DropshipListRow = DropshipConfirmationRow & {
    order: { id: number; number: string } | null;
    customer: string | null;
    customer_ref: string | null;
    own: boolean;
};

export type DropshipIndexProps = {
    status: 'open' | 'billed';
    counts: { open: number; billed: number };
    deliveries: Paginator<DropshipListRow>;
    can: { view_prices: boolean; mark_billed: boolean };
};

export type DropshipConfirmLine = {
    id: number;
    line_no: number;
    item_label: string;
    lot_tracked: boolean;
    ordered: string;
    delivered: string;
    open: string;
    unit: string;
    /** Net PO price in pesos per order unit; null without purchasing.prices.view. */
    unit_cost: string | null;
};

export type DropshipConfirmProps = {
    order: {
        id: number;
        number: string;
        status_label: string;
        supplier_name: string | null;
        customer_name: string | null;
        customer_ref: string | null;
        address: string | null;
    };
    lines: DropshipConfirmLine[];
    defaults: { delivered_on: string };
    tolerancePct: string;
    idempotencyKey: string;
    can: { view_prices: boolean };
};
