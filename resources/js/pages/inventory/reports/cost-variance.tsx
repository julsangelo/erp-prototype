import { Link, router } from '@inertiajs/react';
import {
    cleanQuery,
    Kpi,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { money } from '@/lib/inventory-format';
import { cn } from '@/lib/utils';
import { costVariance, costVarianceExport } from '@/routes/inventory/reports';
import type { Display, Option } from '@/types/inventory';

type Tone = 'danger' | 'success' | 'muted';

type Filters = {
    period: string;
    item: number | null;
    work_center: number | null;
    order: number | null;
};

type OrderRow = {
    id: number;
    number: string;
    product: string;
    good_qty: string;
    standard: Display;
    actual: Display;
    variance: Display;
    tone: Tone;
};

type Breakdown = {
    order: { id: number; number: string };
    standard_unit_cost: Display;
    uom: string;
    bom_version: string | null;
    is_standard: boolean;
    rows: {
        cause: string;
        detail: string | null;
        account: string;
        amount: Display;
        tone: Tone;
    }[];
    total: Display;
    total_tone: Tone;
};

const ALL = 'all';

const toneLabel: Record<Tone, string> = {
    danger: 'Unfavourable',
    success: 'Favourable',
    muted: 'On standard',
};

const amountClass = (tone: Tone) =>
    cn(
        numCell,
        tone === 'danger' && 'text-destructive',
        tone === 'success' && 'text-green-700 dark:text-green-400',
    );

const peso = (value: string) => (value === money(null) ? value : '₱' + value);

/** Signed display: favourable amounts get a leading plus, as on the mockup. */
const signed = (value: Display, tone: Tone) =>
    value === null ? money(value) : tone === 'success' ? '+' + value : value;

export default function CostVariance({
    filters,
    periods,
    products,
    workCenters,
    kpis,
    orders,
    breakdown,
}: {
    filters: Filters;
    periods: Option[];
    products: Option[];
    workCenters: Option[];
    kpis: {
        standard: Display;
        actual: Display;
        variance: Display;
        variance_percent: string | null;
        variance_tone: Tone;
        order_count: number;
        ppv: Display;
        ppv_account: string;
    };
    orders: OrderRow[];
    breakdown: Breakdown | null;
}) {
    const query = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };

        return cleanQuery({
            period: next.period,
            item: next.item,
            work_center: next.work_center,
            order: next.order,
        });
    };
    const go = (patch: Partial<Filters>) =>
        router.get(
            costVariance({ query: query({ ...patch, order: null }) }).url,
        );

    return (
        <AppLayout
            title="Cost variance"
            breadcrumbs={[{ label: 'Reports' }, { label: 'Cost variance' }]}
        >
            <PageHeader
                title="Standard cost variance"
                subtitle="Standard against actual for each closed production order, split by cause."
                actions={
                    <Button asChild size="sm" variant="outline">
                        <a
                            href={
                                costVarianceExport({
                                    query: query({ order: null }),
                                }).url
                            }
                        >
                            Export .xlsx
                        </a>
                    </Button>
                }
            />
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid w-48 gap-1.5 text-xs text-muted-foreground">
                    Period
                    <SelectBox
                        label="Period"
                        value={filters.period}
                        onChange={(period) => go({ period })}
                        options={periods}
                    />
                </div>
                <div className="grid w-64 gap-1.5 text-xs text-muted-foreground">
                    Product
                    <SelectBox
                        label="Product"
                        value={filters.item ? String(filters.item) : ALL}
                        onChange={(value) =>
                            go({ item: value === ALL ? null : Number(value) })
                        }
                        options={[
                            { value: ALL, label: 'All products' },
                            ...products,
                        ]}
                    />
                </div>
                <div className="grid w-56 gap-1.5 text-xs text-muted-foreground">
                    Work center
                    <SelectBox
                        label="Work center"
                        value={
                            filters.work_center
                                ? String(filters.work_center)
                                : ALL
                        }
                        onChange={(value) =>
                            go({
                                work_center:
                                    value === ALL ? null : Number(value),
                            })
                        }
                        options={[{ value: ALL, label: 'All' }, ...workCenters]}
                    />
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Kpi
                    label="Standard cost of output"
                    value={peso(money(kpis.standard))}
                    note={
                        kpis.order_count +
                        (kpis.order_count === 1 ? ' order' : ' orders')
                    }
                />
                <Kpi label="Actual cost" value={peso(money(kpis.actual))} />
                <Kpi
                    label="Net variance"
                    value={peso(signed(kpis.variance, kpis.variance_tone))}
                    tone={
                        kpis.variance_tone === 'muted'
                            ? undefined
                            : kpis.variance_tone
                    }
                    note={
                        toneLabel[kpis.variance_tone].toLowerCase() +
                        (kpis.variance_percent !== null
                            ? ' · ' + kpis.variance_percent + '%'
                            : '')
                    }
                />
                <Kpi
                    label="Purchase price variance"
                    value={peso(money(kpis.ppv))}
                    note={'at receipt, account ' + kpis.ppv_account}
                />
            </div>
            <section className="grid gap-3">
                <h2 className="text-sm font-semibold">By production order</h2>
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Order</TableHead>
                                <TableHead scope="col">Product</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Good qty
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Standard (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Actual (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Variance (₱)
                                </TableHead>
                                <TableHead scope="col">
                                    <span className="sr-only">Result</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {orders.map((row) => (
                                <TableRow
                                    key={row.id}
                                    className={cn(
                                        breakdown?.order.id === row.id &&
                                            'bg-muted/40',
                                    )}
                                >
                                    <TableCell className="font-mono text-xs">
                                        <Link
                                            href={
                                                costVariance({
                                                    query: query({
                                                        order: row.id,
                                                    }),
                                                }).url
                                            }
                                            preserveScroll
                                            className="underline-offset-4 hover:underline"
                                        >
                                            {row.number}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{row.product}</TableCell>
                                    <TableCell className={numCell}>
                                        {row.good_qty}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(row.standard)}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(row.actual)}
                                    </TableCell>
                                    <TableCell
                                        className={amountClass(row.tone)}
                                    >
                                        {signed(row.variance, row.tone)}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge tone={row.tone}>
                                            {toneLabel[row.tone]}
                                        </StatusBadge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {orders.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={7}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No production orders were closed in this
                                        period.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </section>
            {breakdown && (
                <section className="grid gap-3 rounded-md border border-border p-4">
                    <div className="grid gap-1">
                        <h2 className="text-sm font-semibold">
                            {breakdown.order.number} · why the cost differs
                        </h2>
                        <p className="text-xs text-muted-foreground">
                            Standard {peso(money(breakdown.standard_unit_cost))}{' '}
                            per {breakdown.uom || 'unit'}
                            {breakdown.bom_version &&
                                ' (BOM v' + breakdown.bom_version + ')'}
                            {!breakdown.is_standard &&
                                ' · planned cost; the item is not standard-costed, so the variance is not split by cause'}
                        </p>
                    </div>
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Variance</TableHead>
                                <TableHead scope="col">Cause</TableHead>
                                <TableHead scope="col">Account</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Amount (₱)
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {breakdown.rows.map((row) => (
                                <TableRow key={row.cause}>
                                    <TableCell>{row.cause}</TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {row.detail ?? '—'}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {row.account}
                                    </TableCell>
                                    <TableCell
                                        className={amountClass(row.tone)}
                                    >
                                        {signed(row.amount, row.tone)}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {breakdown.rows.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        This order closed on standard.
                                    </TableCell>
                                </TableRow>
                            )}
                            <TableRow className="font-semibold">
                                <TableCell colSpan={3}>Total</TableCell>
                                <TableCell
                                    className={amountClass(
                                        breakdown.total_tone,
                                    )}
                                >
                                    {signed(
                                        breakdown.total,
                                        breakdown.total_tone,
                                    )}
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </section>
            )}
        </AppLayout>
    );
}
