import type { Paginator } from '@/types/inventory';
import type { StatusTab } from '@/types/supplier-invoices';

export type RfqStatus = 'draft' | 'sent' | 'closed' | 'awarded' | 'cancelled';
export type QuoteStatus =
    | 'invited'
    | 'replied'
    | 'declined'
    | 'awarded'
    | 'lost';
export type AgreementStatus = 'draft' | 'active' | 'closed';

export type RfqRow = {
    id: number;
    number: string;
    status: RfqStatus;
    status_label: string;
    reply_by: string | null;
    request: { id: number; number: string } | null;
    items: string;
    suppliers: number;
    replied: number;
    created_at: string | null;
};

export type RfqIndexProps = {
    status: string;
    statusTabs: StatusTab[];
    canManage: boolean;
    rfqs: Paginator<RfqRow>;
};

export type RfqLineView = {
    id: number;
    item: string;
    description: string | null;
    qty: string;
    uom: string;
};

export type RfqQuoteView = {
    id: number;
    supplier: { id: number; code: string; name: string } | null;
    status: QuoteStatus;
    status_label: string;
    currency: string;
    fx_rate: string;
    lead_time_days: number | null;
    payment_terms_days: number | null;
    valid_until: string | null;
    notes: string | null;
    replied_at: string | null;
    lines: {
        rfq_line_id: number;
        unit_price: string | null;
        min_qty: string | null;
    }[];
};

export type ActivityEntry = {
    at: string | null;
    user: string;
    description: string;
};

export type RfqShowProps = {
    rfq: {
        id: number;
        number: string;
        status: RfqStatus;
        status_label: string;
        reply_by: string | null;
        currency: string;
        notes: string | null;
        cancel_reason: string | null;
        created_by: string | null;
        request: { id: number; number: string } | null;
        order: { id: number; number: string } | null;
        lines: RfqLineView[];
        quotes: RfqQuoteView[];
    };
    can: {
        edit: boolean;
        send: boolean;
        reply: boolean;
        close: boolean;
        award: boolean;
        cancel: boolean;
        view_prices: boolean;
        multi_currency: boolean;
    };
    activity: ActivityEntry[];
};

export type CompareCell = {
    quote_id: number;
    unit_price: string | null;
    php_unit_price: string | null;
    total: string | null;
    quoted: boolean;
    best: boolean;
    min_qty: string | null;
    above_need: boolean;
};

export type CompareProps = {
    rfq: {
        id: number;
        number: string;
        status: RfqStatus;
        status_label: string;
        awarded_quote_id: number | null;
        invited: number;
    };
    lines: (RfqLineView & { cells: CompareCell[] })[];
    quotes: {
        id: number;
        supplier: string;
        status: QuoteStatus;
        status_label: string;
        currency: string;
        fx_rate: string;
        lead_time_days: number | null;
        best_lead_time: boolean;
        payment_terms_days: number | null;
        valid_until: string | null;
        expired: boolean;
        total: string | null;
        complete: boolean;
        can_award: boolean;
    }[];
    can: { view_prices: boolean };
};

export type SourcingItemOption = {
    id: number;
    sku: string;
    name: string;
    default_uom_id: number;
    uoms: { id: number; symbol: string }[];
};

export type RfqFormProps = {
    rfq: {
        id: number;
        number: string;
        request_id: number | null;
        reply_by: string | null;
        currency: string;
        notes: string | null;
        supplier_ids: number[];
        lines: {
            request_line_id: number | null;
            item_id: number;
            description: string | null;
            qty: string;
            uom_id: number;
        }[];
    } | null;
    prefill: {
        request: { id: number; number: string };
        lines: {
            request_line_id: number;
            item_id: number;
            description: string;
            qty: string;
            uom_id: number;
        }[];
    } | null;
    requests: { id: number; number: string }[];
    options: {
        suppliers: { id: number; code: string; name: string }[];
        items: SourcingItemOption[];
        currencies: string[];
        multi_currency: boolean;
    };
};

export type AgreementRow = {
    id: number;
    number: string;
    status: AgreementStatus;
    status_label: string;
    supplier: string | null;
    valid_from: string;
    valid_to: string;
    items: string;
    called_off_pct: string;
};

export type AgreementIndexProps = {
    status: string;
    statusTabs: StatusTab[];
    canManage: boolean;
    agreements: Paginator<AgreementRow>;
};

export type AgreementShowProps = {
    agreement: {
        id: number;
        number: string;
        status: AgreementStatus;
        status_label: string;
        supplier: { id: number; code: string; name: string } | null;
        valid_from: string;
        valid_to: string;
        currency: string;
        notes: string | null;
        close_reason: string | null;
        lines: {
            id: number;
            item: string;
            uom: string;
            qty_agreed: string;
            qty_called_off: string;
            remaining: string;
            unit_price: string | null;
            min_call_off_qty: string | null;
            overrun_pct: string;
        }[];
        call_offs: {
            order_id: number;
            order_number: string;
            order_date: string | null;
            expected_date: string | null;
            item: string;
            qty: string;
            uom: string;
            status_label: string | null;
        }[];
    };
    can: {
        edit: boolean;
        activate: boolean;
        close: boolean;
        view_prices: boolean;
    };
    activity: ActivityEntry[];
};

export type AgreementFormProps = {
    agreement: {
        id: number;
        number: string;
        supplier_id: number;
        valid_from: string;
        valid_to: string;
        currency: string;
        notes: string | null;
        lines: {
            item_id: number;
            uom_id: number;
            qty_agreed: string;
            unit_price: string;
            min_call_off_qty: string | null;
            overrun_pct: string;
        }[];
    } | null;
    options: {
        suppliers: {
            id: number;
            code: string;
            name: string;
            currency: string;
        }[];
        items: SourcingItemOption[];
        currencies: string[];
        multi_currency: boolean;
    };
};
