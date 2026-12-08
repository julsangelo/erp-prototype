import type { Paginator } from '@/types/inventory';

export type SupplierInvoiceStatus =
    | 'draft'
    | 'matched'
    | 'exception'
    | 'on_hold'
    | 'posted'
    | 'voided';

export type MatchStatusKey = 'ok' | 'price' | 'qty' | 'no_receipt';

export type DebitMemoStatus = 'draft' | 'posted' | 'applied' | 'cancelled';

export type OrderRef = { id: number; number: string };

export type StatusTab = { value: string; label: string; count: number };

export type SupplierInvoiceRow = {
    id: number;
    number: string;
    supplier_invoice_no: string;
    supplier: string;
    invoice_date: string;
    due_date: string;
    currency: string;
    total: string | null;
    status: SupplierInvoiceStatus;
    status_label: string;
    exception_type: MatchStatusKey | null;
    exception_label: string | null;
    orders: OrderRef[];
};

export type SupplierInvoiceIndexProps = {
    filters: {
        search: string;
        status: string;
        supplier: number | null;
        per_page: number;
        page: number;
    };
    pageSizes: number[];
    statusTabs: StatusTab[];
    canViewPrices: boolean;
    suppliers: { id: number; name: string }[];
    exportDefaults: { from: string; to: string };
    invoices: Paginator<SupplierInvoiceRow>;
};

export type InvoiceAbilities = {
    update: boolean;
    match: boolean;
    hold: boolean;
    request_credit_memo: boolean;
    accept_difference: boolean;
    accept_blocked: string | null;
    debit_memo: boolean;
    post: boolean;
    cancel: boolean;
    void: boolean;
};

export type JournalRow = {
    id: number;
    date: string;
    debit: string;
    credit: string;
    amount: string;
    memo: string | null;
};

export type SupplierInvoiceShowLine = {
    id: number;
    line_no: number;
    order: OrderRef | null;
    label: string;
    line_type: string | null;
    unit: string;
    qty_ordered: string;
    qty_received: string;
    qty: string;
    po_price: string | null;
    unit_price: string | null;
    amount: string | null;
    vat_type: string;
    ewt: string | null;
    match_status: MatchStatusKey | null;
    match_label: string | null;
    detail: string | null;
    billed: string | null;
    variance: string | null;
};

export type SupplierInvoiceShowProps = {
    invoice: {
        id: number;
        number: string;
        supplier_invoice_no: string;
        supplier: {
            id: number;
            code: string;
            name: string;
            tin: string | null;
        } | null;
        invoice_date: string;
        due_date: string;
        currency: string;
        fx_rate: string | null;
        status: SupplierInvoiceStatus;
        status_label: string;
        match_mode: string;
        exception_type: MatchStatusKey | null;
        exception_label: string | null;
        hold_reason: string | null;
        resolution: string | null;
        resolved_by: string | null;
        resolved_at: string | null;
        notes: string | null;
        created_by: string | null;
        posted_by: string | null;
        posted_at: string | null;
        voided_by: string | null;
        voided_at: string | null;
        void_reason: string | null;
        orders: OrderRef[];
        totals: {
            subtotal: string | null;
            vat: string | null;
            total: string | null;
            ewt: string | null;
            net_payable: string | null;
            total_php: string | null;
        };
        lines: SupplierInvoiceShowLine[];
        journal: JournalRow[];
        debit_memos: {
            id: number;
            number: string;
            status_label: string;
            total: string | null;
        }[];
    };
    can: InvoiceAbilities;
};

export type SupplierInvoiceFormLine = {
    purchase_order_line_id: number;
    order_id: number;
    order_number: string;
    line_no: number;
    line_type: string;
    label: string;
    unit: string;
    qty_ordered: string;
    qty_received: string;
    qty_invoiced: string;
    po_price: string | null;
    vat_type: string;
    ewt_rate: string;
    qty: string;
    unit_price: string;
};

export type InvoiceableOrder = {
    id: number;
    number: string;
    supplier: string;
    order_date: string;
};

export type SupplierInvoiceFormProps = {
    invoice: {
        id: number;
        number: string;
        supplier_invoice_no: string;
        invoice_date: string;
        due_date: string;
        fx_rate: string | null;
        notes: string | null;
        status: SupplierInvoiceStatus;
    } | null;
    supplier: {
        id: number;
        name: string;
        payment_terms_days: number;
        match_mode: string;
    } | null;
    currency: string;
    fx_rate: string | null;
    multiCurrency: boolean;
    orders: OrderRef[];
    lines: SupplierInvoiceFormLine[];
    addableOrders: InvoiceableOrder[];
    pickableOrders: InvoiceableOrder[];
    defaults: { invoice_date: string };
    settings: { prices_include_vat: boolean; ewt_enabled: boolean };
    canViewPrices: boolean;
};

export type ExceptionRow = SupplierInvoiceRow & {
    order: OrderRef | null;
    detail: string;
    over_by: string | null;
    hold_reason: string | null;
    resolution: string | null;
};

export type ExceptionDetail = {
    id: number;
    number: string;
    supplier_invoice_no: string;
    supplier: string;
    status: SupplierInvoiceStatus;
    status_label: string;
    exception_type: MatchStatusKey | null;
    match_mode: string;
    rule: string;
    hold_reason: string | null;
    resolution: string | null;
    created_by: string | null;
    rows: {
        key: string;
        label: string;
        po: string | null;
        received: string | null;
        invoice: string | null;
        difference: string | null;
    }[];
    variance: string | null;
    debit_memo_total: string | null;
    can: InvoiceAbilities;
};

export type MatchingExceptionsProps = {
    type: string;
    types: { value: string; label: string }[];
    total: number;
    canViewPrices: boolean;
    rows: ExceptionRow[];
    selected: ExceptionDetail | null;
};

export type DebitMemoView = {
    id: number;
    number: string;
    supplier: { id: number; name: string; tin: string | null } | null;
    invoice: {
        id: number;
        number: string;
        supplier_invoice_no: string;
    } | null;
    source: string;
    currency: string;
    fx_rate: string | null;
    amount: string | null;
    vat_amount: string | null;
    total: string | null;
    status: DebitMemoStatus;
    status_label: string;
    reason: string;
    created_by: string | null;
    created_at: string | null;
    posted_by: string | null;
    posted_at: string | null;
    journal: JournalRow[];
};

export type DebitMemoIndexProps = {
    status: string;
    statusTabs: StatusTab[];
    canViewPrices: boolean;
    memos: Paginator<DebitMemoView>;
};

export type DebitMemoShowProps = {
    memo: DebitMemoView;
    can: { post: boolean };
};
