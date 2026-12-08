import type { StatusTone } from '@/components/status-badge';
import type {
    DebitMemoStatus,
    MatchStatusKey,
    SupplierInvoiceStatus,
} from '@/types/supplier-invoices';

export const invoiceStatusTones: Record<SupplierInvoiceStatus, StatusTone> = {
    draft: 'draft',
    matched: 'info',
    exception: 'danger',
    on_hold: 'warning',
    posted: 'success',
    voided: 'muted',
};

export const matchTones: Record<MatchStatusKey, StatusTone> = {
    ok: 'success',
    price: 'danger',
    qty: 'warning',
    no_receipt: 'danger',
};

export const debitMemoTones: Record<DebitMemoStatus, StatusTone> = {
    draft: 'draft',
    posted: 'success',
    applied: 'muted',
    cancelled: 'muted',
};
