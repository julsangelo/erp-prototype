const amount = new Intl.NumberFormat('en-PH', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 2,
});

const money = new Intl.NumberFormat('en-PH', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
});

/** "50000.01" → "₱50,000.01"; whole amounts drop the decimals. */
export function peso(value: string | number): string {
    return '₱' + amount.format(Number(value));
}

/** Always two decimals, e.g. "₱1,400,000.00". */
export function pesoExact(value: string | number): string {
    return '₱' + money.format(Number(value));
}

const dateFormat = new Intl.DateTimeFormat('en-PH', {
    day: 'numeric',
    month: 'short',
    year: 'numeric',
});

export function formatDate(value: string | null): string {
    return value ? dateFormat.format(new Date(value)) : '—';
}

export const fieldStyle =
    'h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50';

export const invalidLabel =
    'data-invalid:text-xs data-invalid:text-destructive';
