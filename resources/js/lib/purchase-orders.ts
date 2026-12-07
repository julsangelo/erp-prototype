import type { StatusTone } from '@/components/status-badge';
import type { LineTypeKey, PurchaseOrderStatus } from '@/types/purchase-orders';

export const orderStatusTones: Record<PurchaseOrderStatus, StatusTone> = {
    draft: 'draft',
    for_approval: 'warning',
    approved: 'info',
    sent: 'info',
    partially_received: 'warning',
    received: 'success',
    billed: 'success',
    closed: 'muted',
    cancelled: 'danger',
};

export const lineTypeTones: Record<LineTypeKey, string> = {
    stock: 'border-blue-200 bg-blue-50 text-blue-700 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300',
    non_stock:
        'border-neutral-200 bg-neutral-100 text-neutral-700 dark:border-border dark:bg-muted dark:text-muted-foreground',
    service:
        'border-violet-200 bg-violet-50 text-violet-700 dark:border-violet-500/30 dark:bg-violet-500/10 dark:text-violet-300',
    asset: 'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-300',
};

const shortDate = new Intl.DateTimeFormat('en-PH', {
    day: 'numeric',
    month: 'short',
});

/** "2026-12-04" → "4 Dec"; null → "—". */
export function dayMonth(value: string | null): string {
    return value ? shortDate.format(new Date(value + 'T00:00:00')) : '—';
}
