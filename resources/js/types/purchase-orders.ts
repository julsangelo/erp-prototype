import type { DropshipOrderPart } from '@/types/dropship';
import type { Paginator } from '@/types/inventory';
import type {
    DebitMemoStatus,
    SupplierInvoiceStatus,
} from '@/types/supplier-invoices';
import type { OrderLandedCosts } from '@/types/landed-costs';
import type { OrderReturns } from '@/types/vendor-returns';

export type PurchaseOrderStatus =
    | 'draft'
    | 'for_approval'
    | 'approved'
    | 'sent'
    | 'partially_received'
    | 'received'
    | 'billed'
    | 'closed'
    | 'cancelled';

export type LineTypeKey =
    | 'stock'
    | 'non_stock'
    | 'service'
    | 'asset'
    | 'subcontract';

export type Option = { value: string; label: string };

export type PurchaseOrderRow = {
    id: number;
    number: string;
    revision: number;
    supplier: string;
    order_date: string;
    expected_date: string | null;
    line_types: string;
    currency: string;
    /** Null without purchasing.prices.view. */
    total: string | null;
    received: string | null;
    status: PurchaseOrderStatus;
    status_label: string;
    pending_amendment: boolean;
    is_dropship: boolean;
};

export type PurchaseOrderIndexProps = {
    filters: {
        search: string;
        status: string;
        supplier: number | null;
        line_type: string;
        per_page: number;
        page: number;
    };
    pageSizes: number[];
    statusTabs: { value: string; label: string; count: number }[];
    canViewPrices: boolean;
    /** Money values are in pesos, null without purchasing.prices.view. */
    kpis: {
        open_count: number;
        open_value: string | null;
        waiting_count: number;
        oldest_waiting_days: number | null;
        late_count: number;
        grni_value: string | null;
        grni_count: number;
    };
    suppliers: { id: number; name: string }[];
    lineTypes: Option[];
    orders: Paginator<PurchaseOrderRow>;
};

export type ApprovalTimelineStep = {
    step: number;
    role_name: string | null;
    approver_name: string | null;
    status: string;
    status_label: string;
    acted_at: string | null;
    comment: string | null;
};

export type PurchaseOrderShowLine = {
    id: number;
    line_no: number;
    line_type: LineTypeKey;
    line_type_label: string;
    item: string | null;
    description: string;
    detail: string | null;
    deliver_to: string | null;
    qty: string;
    unit: string;
    /** Null without purchasing.prices.view (as every amount on the show page). */
    unit_price: string | null;
    amount: string | null;
    vat_type_label: string;
    ewt: string | null;
    qty_received: string;
    receipt: string;
};

export type PurchaseOrderShowProps = {
    order: {
        id: number;
        number: string;
        revision: number;
        status: PurchaseOrderStatus;
        status_label: string;
        order_date: string;
        expected_date: string | null;
        department: string | null;
        ship_to: string | null;
        buyer_name: string | null;
        created_by: string | null;
        currency: string;
        fx_rate: string;
        payment_terms_days: number;
        match_mode_label: string;
        notes: string | null;
        dropship: {
            customer_name: string | null;
            contact: string | null;
            phone: string | null;
            address: string | null;
            customer_ref: string | null;
        } | null;
        void_reason: string | null;
        cancelled_by: string | null;
        submitted_at: string | null;
        approved_at: string | null;
        sent_at: string | null;
        cancelled_at: string | null;
        supplier: {
            id: number;
            code: string;
            name: string;
            tin: string | null;
            vat_status_label: string;
            matching: string;
        } | null;
        lines: PurchaseOrderShowLine[];
        totals: {
            vatable: string | null;
            zero_rated_exempt: string | null;
            vat: string | null;
            total: string | null;
            total_php: string | null;
            ewt: string | null;
            net_payable: string | null;
            ewt_note: string | null;
            prices_include_vat: boolean;
            ewt_enabled: boolean;
        };
        has_receipts: boolean;
        requests: { id: number; number: string }[];
        rfq: { id: number; number: string } | null;
        agreements: { id: number; number: string }[];
    };
    steps: {
        status: string;
        label: string;
        state: 'done' | 'current' | 'upcoming';
    }[];
    nextStep: string;
    approval: ApprovalTimelineStep[];
    rejection: {
        by: string | null;
        comment: string | null;
        at: string | null;
    } | null;
    pendingAmendment: {
        revision: number;
        change_note: string | null;
        created_by: string | null;
        created_at: string | null;
        current_total: string | null;
        new_total: string | null;
        changes: string[];
    } | null;
    revisions: {
        revision: number;
        status: string;
        status_label: string;
        date: string | null;
        summary: string;
        change_note: string | null;
        created_by: string | null;
        approved_by: string | null;
        rejected_by: string | null;
        rejection_comment: string | null;
        total: string | null;
    }[];
    activity: { at: string | null; user: string; description: string }[];
    billing: {
        invoices: {
            id: number;
            number: string;
            supplier_invoice_no: string;
            invoice_date: string;
            status: SupplierInvoiceStatus;
            status_label: string;
            total: string | null;
            currency: string;
        }[];
        debit_memos: {
            id: number;
            number: string;
            invoice_number: string | null;
            status: DebitMemoStatus;
            status_label: string;
            total: string | null;
            currency: string;
        }[];
    };
    receiving: PurchaseOrderReceiving;
    returns: OrderReturns;
    landedCosts: OrderLandedCosts;
    can: {
        update: boolean;
        submit: boolean;
        send: boolean;
        cancel: boolean;
        amend: boolean;
        view_prices: boolean;
    };
};

export type PurchaseOrderFormLine = {
    id: number | null;
    request_line_id?: number | null;
    agreement_line_id?: number | null;
    line_type: LineTypeKey;
    item_id: number | null;
    description: string | null;
    expense_account: string | null;
    asset_class: string | null;
    bom_id?: number | null;
    deliver_to_location_id: number | null;
    qty: string | null;
    uom_id: number | null;
    uom_label: string | null;
    unit_price: string | null;
    vat_type: string;
    ewt_atc: string | null;
    expected_date: string | null;
    qty_received: string | null;
};

export type PurchaseOrderFormProps = {
    mode: 'create' | 'edit' | 'amend';
    order: {
        id: number;
        number: string;
        revision: number;
        next_revision: number;
        status: PurchaseOrderStatus;
        supplier_id: number;
        supplier_name: string | null;
        order_date: string;
        expected_date: string | null;
        department_id: number | null;
        ship_to_location_id: number | null;
        currency: string;
        fx_rate: string | null;
        payment_terms_days: number;
        notes: string | null;
        is_dropship?: boolean;
        dropship_customer_name?: string | null;
        dropship_contact?: string | null;
        dropship_phone?: string | null;
        dropship_address?: string | null;
        dropship_customer_ref?: string | null;
        lines: PurchaseOrderFormLine[];
    } | null;
    defaults: { order_date: string };
    options: {
        expenseAccounts: { code: string; name: string; status: string }[];
        suppliers: {
            id: number;
            code: string;
            name: string;
            payment_terms_days: number;
            currency: string;
            vat_status: string;
            default_ewt_atc: string | null;
            service_ewt_atc: string | null;
            default_line_type: LineTypeKey;
            is_subcontractor?: boolean;
        }[];
        items: {
            id: number;
            sku: string;
            name: string;
            stockable: boolean;
            default_uom_id: number;
            uoms: { id: number; symbol: string }[];
        }[];
        boms?: {
            id: number;
            item_id: number;
            label: string;
            active: boolean;
        }[];
        locations: { id: number; label: string }[];
        departments: { id: number; code: string; name: string }[];
        lineTypes: Option[];
        vatTypes: Option[];
        ewtCodes: { code: string; label: string; rate: string }[];
        currencies: string[];
        agreements: AgreementOption[];
    };
    settings: { prices_include_vat: boolean; ewt_enabled: boolean };
    prefill?: PurchaseOrderPrefill;
};

/** An active, in-date blanket agreement line a stock line can be called off from. */
export type AgreementOption = {
    id: number;
    agreement_id: number;
    number: string;
    supplier_id: number;
    currency: string;
    item_id: number;
    uom_id: number;
    unit_price: string | null;
    min_call_off_qty: string | null;
    remaining: string | null;
};

/** Open lines of an approved purchase request, to start a purchase order from. */
export type PurchaseOrderPrefill = {
    request: { id: number; number: string; department_id: number | null };
    supplier_id: number | null;
    lines: {
        request_line_id: number;
        line_type: LineTypeKey;
        item_id: number;
        description: string;
        qty: string | null;
        uom_id: number;
        unit_price: string | null;
        price_source: 'agreement' | 'price_list' | 'estimate' | null;
        agreement_line_id?: number | null;
        needed_by: string | null;
    }[];
};

export type PurchaseOrderReceiving = {
    receipts: {
        id: number;
        number: string;
        status: string;
        status_label: string;
        posting_date: string;
        line_count: number;
        is_reversal: boolean;
        reversed: boolean;
        can_request_approval: boolean;
        over_receipt:
            | 'for_approval'
            | 'approved'
            | 'rejected'
            | 'cancelled'
            | null;
    }[];
    deliveries: {
        id: number;
        line: string | null;
        qty: string;
        date: string;
        by: string | null;
        note: string | null;
    }[];
    acceptances: {
        id: number;
        line: string | null;
        pct: string;
        cumulative_pct: string;
        date: string;
        by: string | null;
        note: string | null;
    }[];
    closed: { at: string; by: string | null; reason: string | null } | null;
    tolerance_pct: string;
    delivery_lines: {
        id: number;
        label: string;
        line_type: LineTypeKey;
        open: string;
        unit: string;
    }[];
    service_lines: { id: number; label: string; accepted_pct: string }[];
    /** Drop-ship deliveries; null for other orders and while drop-ship is off. */
    dropship: DropshipOrderPart | null;
    can: {
        receive: boolean;
        confirm_delivery: boolean;
        accept_service: boolean;
        close: boolean;
    };
};

export type ReceiveLine = {
    id: number;
    line_no: number;
    item_id: number;
    item_label: string;
    tracking: 'none' | 'lot' | 'serial';
    has_expiry: boolean;
    ordered: string;
    received: string;
    open: string;
    uom_id: number;
    unit: string;
    uoms: { id: number; symbol: string }[];
    deliver_to_location_id: number | null;
    /** Net PO price in pesos per order unit; null without purchasing.prices.view. */
    unit_cost: string | null;
};

export type ReceiveGoodsProps = {
    order: {
        id: number;
        number: string;
        status_label: string;
        supplier_name: string | null;
        currency: string;
        fx_rate: string;
    };
    lines: ReceiveLine[];
    locations: { id: number; label: string }[];
    defaults: { posting_date: string; location_id: number | null };
    tolerancePct: string;
    idempotencyKey: string;
    can: { post: boolean; view_prices: boolean };
};
