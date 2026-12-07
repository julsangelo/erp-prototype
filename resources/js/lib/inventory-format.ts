import type { StatusTone } from '@/components/status-badge';
import type { Display } from '@/types/inventory';

/** Shown where a value is hidden by permission or not applicable. */
export const HIDDEN = '—';

/** Values arrive preformatted; null means hidden. */
export function money(value: Display | undefined): string {
    return value === null || value === undefined || value === ''
        ? HIDDEN
        : value;
}

export function qty(value: string | null | undefined): string {
    return value === null || value === undefined || value === ''
        ? HIDDEN
        : value;
}

/** Strip display formatting (currency, thousands separators) for form inputs. */
export function rawNumber(value: string | null | undefined): string {
    return (value ?? '').replace(/[^0-9.-]/g, '');
}

/** Preview-only multiplication (qty x uom factor), rounded to 4 dp. */
export function previewBase(qtyValue: string, factor: string | undefined) {
    const q = Number(qtyValue);
    const f = Number(factor);

    if (!qtyValue || !factor || Number.isNaN(q) || Number.isNaN(f)) {
        return null;
    }

    return (Math.round(q * f * 10000) / 10000).toLocaleString('en-US', {
        maximumFractionDigits: 4,
    });
}

export const documentStatusLabels: Record<string, string> = {
    draft: 'Draft',
    for_approval: 'For approval',
    in_transit: 'In transit',
    posted: 'Posted',
    cancelled: 'Cancelled',
};

export const documentStatusTones: Record<string, StatusTone> = {
    draft: 'draft',
    for_approval: 'warning',
    in_transit: 'info',
    posted: 'success',
    cancelled: 'muted',
};

export const countStatusLabels: Record<string, string> = {
    draft: 'Draft',
    counting: 'Counting',
    for_approval: 'For approval',
    posted: 'Posted',
    cancelled: 'Cancelled',
};

export const countStatusTones: Record<string, StatusTone> = {
    draft: 'draft',
    counting: 'info',
    for_approval: 'warning',
    posted: 'success',
    cancelled: 'muted',
};
