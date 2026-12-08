import type { StatusTone } from '@/components/status-badge';
import {
    add,
    divide,
    multiply,
    parseDecimal,
    roundTo,
    subtract,
    ZERO,
} from '@/lib/decimal';
import type { Decimal } from '@/lib/decimal';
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
    subcontract:
        'border-teal-200 bg-teal-50 text-teal-700 dark:border-teal-500/30 dark:bg-teal-500/10 dark:text-teal-300',
};

const shortDate = new Intl.DateTimeFormat('en-PH', {
    day: 'numeric',
    month: 'short',
});

/** "2026-12-04" → "4 Dec"; null → "—". */
export function dayMonth(value: string | null): string {
    return value ? shortDate.format(new Date(value + 'T00:00:00')) : '—';
}

const VAT_RATE = parseDecimal('0.12') as Decimal;
const VAT_DIVISOR = parseDecimal('1.12') as Decimal;
const HUNDRED = parseDecimal('100') as Decimal;
const SCALE = 4;

export type PreviewLine = {
    qty: string;
    unit_price: string;
    vat_type: string;
    /** EWT rate in percent, e.g. "1"; empty when none applies. */
    ewt_rate: string;
};

export type PreviewTotals = {
    base: Decimal;
    vat: Decimal;
    total: Decimal;
    ewt: Decimal;
    net_payable: Decimal;
};

/** qty × unit price at 4 dp HALF_UP; blank or invalid input counts as zero. */
export function previewAmount(
    line: Pick<PreviewLine, 'qty' | 'unit_price'>,
): Decimal {
    const qty = parseDecimal(line.qty) ?? ZERO;
    const price = parseDecimal(line.unit_price) ?? ZERO;

    return roundTo(multiply(qty, price), SCALE);
}

/**
 * Live totals of the purchase order form, computed exactly like PurchaseOrderCalculator
 * (BigDecimal, 4 dp HALF_UP) so the preview matches what the server saves.
 */
export function previewTotals(
    lines: PreviewLine[],
    settings: { prices_include_vat: boolean; ewt_enabled: boolean },
): PreviewTotals {
    let base = ZERO;
    let vat = ZERO;
    let ewt = ZERO;

    for (const line of lines) {
        const amount = previewAmount(line);
        let lineBase = amount;
        let lineVat = ZERO;

        if (line.vat_type === 'vatable') {
            if (settings.prices_include_vat) {
                lineBase = divide(amount, VAT_DIVISOR, SCALE);
                lineVat = subtract(amount, lineBase);
            } else {
                lineVat = roundTo(multiply(amount, VAT_RATE), SCALE);
            }
        }

        const rate = settings.ewt_enabled ? parseDecimal(line.ewt_rate) : null;

        if (rate !== null) {
            ewt = add(ewt, divide(multiply(lineBase, rate), HUNDRED, SCALE));
        }

        base = add(base, lineBase);
        vat = add(vat, lineVat);
    }

    const total = add(base, vat);

    return { base, vat, total, ewt, net_payable: subtract(total, ewt) };
}
