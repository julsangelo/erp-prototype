/**
 * Exact non-negative decimal arithmetic for previews that must match the server (Brick\Math, HALF_UP).
 * A value is n / 10^scale.
 */
export type Decimal = { n: bigint; scale: number };

const pow10 = (exponent: number) => 10n ** BigInt(exponent);

export function parseDecimal(value: string): Decimal | null {
    const clean = value.replace(/[,\s]/g, '');

    if (!/^\d+(\.\d+)?$/.test(clean)) {
        return null;
    }

    const [whole, fraction = ''] = clean.split('.');

    return { n: BigInt(whole + fraction), scale: fraction.length };
}

export const ZERO: Decimal = { n: 0n, scale: 0 };

/** Both values at the larger of their scales. */
function align(a: Decimal, b: Decimal): [bigint, bigint, number] {
    const scale = Math.max(a.scale, b.scale);

    return [a.n * pow10(scale - a.scale), b.n * pow10(scale - b.scale), scale];
}

export function add(a: Decimal, b: Decimal): Decimal {
    const [x, y, scale] = align(a, b);

    return { n: x + y, scale };
}

/** a − b; callers keep a ≥ b, since values are non-negative. */
export function subtract(a: Decimal, b: Decimal): Decimal {
    const [x, y, scale] = align(a, b);

    return { n: x - y, scale };
}

export function multiply(a: Decimal, b: Decimal): Decimal {
    return { n: a.n * b.n, scale: a.scale + b.scale };
}

/** a ÷ b rounded HALF_UP to `scale` places. */
export function divide(a: Decimal, b: Decimal, scale: number): Decimal {
    const numerator = a.n * pow10(b.scale + scale);
    const denominator = b.n * pow10(a.scale);
    let quotient = numerator / denominator;

    if (2n * (numerator % denominator) >= denominator) {
        quotient += 1n;
    }

    return { n: quotient, scale };
}

/** Round HALF_UP to `scale` places. */
export function roundTo(a: Decimal, scale: number): Decimal {
    if (a.scale <= scale) {
        return { n: a.n * pow10(scale - a.scale), scale };
    }

    const divisor = pow10(a.scale - scale);
    let quotient = a.n / divisor;

    if (2n * (a.n % divisor) >= divisor) {
        quotient += 1n;
    }

    return { n: quotient, scale };
}

export function isZero(a: Decimal): boolean {
    return a.n === 0n;
}

/** "1234.5" style with thousands separators, keeping `a.scale` decimals. */
export function formatDecimal(a: Decimal): string {
    const digits = a.n.toString().padStart(a.scale + 1, '0');
    const whole = digits.slice(0, digits.length - a.scale);
    const fraction = a.scale > 0 ? digits.slice(digits.length - a.scale) : '';
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, ',');

    return fraction ? grouped + '.' + fraction : grouped;
}
