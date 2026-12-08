import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import { PageHeader, SelectBox, TabBar } from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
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
import { create, index, show } from '@/routes/manufacturing/orders';
import { orderStatusTones } from '@/types/manufacturing';
import type { OrderListRow } from '@/types/manufacturing';

type View = 'board' | 'list';

const columns = [
    { key: 'draft', label: 'Draft' },
    { key: 'released', label: 'Released' },
    { key: 'in_progress', label: 'In progress' },
    { key: 'completed', label: 'Completed' },
    { key: 'closed', label: 'Closed' },
];

export default function ProductionOrdersIndex({
    orders,
    filters,
    statusCounts,
    kpis,
    workCenters,
    can,
}: {
    orders: OrderListRow[];
    filters: { search: string; work_center: number | null; due: string };
    statusCounts: Record<string, number>;
    kpis: {
        open: number;
        short: number;
        short_example: string | null;
        due_this_week: number;
        wip_value: string | null;
    };
    workCenters: { id: number; code: string; name: string }[];
    can: { create: boolean };
}) {
    const [view, setView] = useState<View>('board');
    const [search, setSearch] = useState(filters.search);

    function visit(next: Partial<typeof filters>) {
        const merged = { ...filters, ...next };
        router.get(
            index().url,
            {
                search: merged.search,
                work_center: merged.work_center ?? '',
                due: merged.due,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        visit({ search });
    }

    return (
        <AppLayout
            title="Production orders"
            breadcrumbs={[
                { label: 'Manufacturing' },
                { label: 'Production orders' },
            ]}
        >
            <PageHeader
                title="Production orders"
                subtitle="Every order by status, with material shortages flagged before release."
                actions={
                    can.create && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New order</Link>
                        </Button>
                    )
                }
            />
            <form
                role="search"
                onSubmit={submit}
                className="flex flex-wrap items-center gap-2"
            >
                <label htmlFor="order-search" className="sr-only">
                    Order no. or product
                </label>
                <Input
                    id="order-search"
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="Order no. or product…"
                    className="h-9 w-64"
                />
                <SelectBox
                    label="Work center"
                    size="sm"
                    className="w-52"
                    value={String(filters.work_center ?? 'all')}
                    options={[
                        { value: 'all', label: 'All work centers' },
                        ...workCenters.map((center) => ({
                            value: String(center.id),
                            label: center.code + ' ' + center.name,
                        })),
                    ]}
                    onChange={(value) =>
                        visit({
                            work_center: value === 'all' ? null : Number(value),
                        })
                    }
                />
                <SelectBox
                    label="Due"
                    size="sm"
                    className="w-40"
                    value={filters.due || 'any'}
                    options={[
                        { value: 'any', label: 'Any due date' },
                        { value: '14d', label: 'Next 14 days' },
                        { value: 'month', label: 'This month' },
                        { value: 'overdue', label: 'Overdue' },
                    ]}
                    onChange={(value) =>
                        visit({ due: value === 'any' ? '' : value })
                    }
                />
                <Button type="submit" size="sm" variant="outline">
                    Search
                </Button>
            </form>
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <Kpi
                    label="Open orders"
                    value={String(kpis.open)}
                    note="draft to completed"
                />
                <Kpi
                    label="Short on materials"
                    value={String(kpis.short)}
                    note={kpis.short_example ?? undefined}
                    danger={kpis.short > 0}
                />
                <Kpi label="Due this week" value={String(kpis.due_this_week)} />
                {kpis.wip_value !== null && (
                    <Kpi
                        label="WIP value"
                        value={'₱' + money(kpis.wip_value)}
                    />
                )}
            </div>
            <TabBar<View>
                label="View"
                value={view}
                onChange={setView}
                tabs={[
                    { key: 'board', label: 'Board' },
                    { key: 'list', label: 'List', count: orders.length },
                ]}
            />
            <div
                id={'panel-' + view}
                role="tabpanel"
                aria-labelledby={'tab-' + view}
            >
                {view === 'board' ? (
                    <div className="grid gap-3 md:grid-cols-3 xl:grid-cols-5">
                        {columns.map((column) => {
                            const cards = orders.filter(
                                (order) => order.status === column.key,
                            );

                            return (
                                <section
                                    key={column.key}
                                    aria-label={column.label}
                                    className="grid content-start gap-2 rounded-md bg-muted/40 p-2"
                                >
                                    <h2 className="flex items-center justify-between px-1 text-sm font-semibold">
                                        <span>{column.label}</span>
                                        <span className="text-xs text-muted-foreground tabular-nums">
                                            {statusCounts[column.key] ?? 0}
                                        </span>
                                    </h2>
                                    {cards.map((order) => (
                                        <Link
                                            key={order.id}
                                            href={show(order.id).url}
                                            className="grid gap-1 rounded-md border border-border bg-background p-3 text-sm hover:border-foreground/40 focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none"
                                        >
                                            <span className="flex justify-between gap-2">
                                                <span className="flex items-center gap-1 font-mono text-xs font-medium">
                                                    {order.number}
                                                    {order.order_type ===
                                                        'subcontract' && (
                                                        <StatusBadge tone="info">
                                                            Subcontract
                                                        </StatusBadge>
                                                    )}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    due {order.due}
                                                </span>
                                            </span>
                                            <span>{order.item}</span>
                                            <span className="text-xs text-muted-foreground tabular-nums">
                                                {order.qty}
                                            </span>
                                            {order.note &&
                                                (order.note_tone === 'muted' ? (
                                                    <span className="text-xs text-muted-foreground">
                                                        {order.note}
                                                    </span>
                                                ) : (
                                                    <StatusBadge
                                                        tone={order.note_tone}
                                                    >
                                                        {order.note}
                                                    </StatusBadge>
                                                ))}
                                        </Link>
                                    ))}
                                </section>
                            );
                        })}
                    </div>
                ) : (
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Order</TableHead>
                                    <TableHead scope="col">Product</TableHead>
                                    <TableHead scope="col">Qty</TableHead>
                                    <TableHead scope="col">Due</TableHead>
                                    <TableHead scope="col">Note</TableHead>
                                    <TableHead scope="col">Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {orders.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={6}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No production orders match.
                                        </TableCell>
                                    </TableRow>
                                )}
                                {orders.map((order) => (
                                    <TableRow key={order.id}>
                                        <TableCell>
                                            <Link
                                                href={show(order.id).url}
                                                className="font-mono text-xs hover:underline"
                                            >
                                                {order.number}
                                            </Link>
                                            {order.order_type ===
                                                'subcontract' && (
                                                <>
                                                    {' '}
                                                    <StatusBadge tone="info">
                                                        Subcontract
                                                    </StatusBadge>
                                                </>
                                            )}
                                        </TableCell>
                                        <TableCell>{order.item}</TableCell>
                                        <TableCell className="tabular-nums">
                                            {order.qty}
                                        </TableCell>
                                        <TableCell>{order.due}</TableCell>
                                        <TableCell>
                                            {order.note && (
                                                <StatusBadge
                                                    tone={order.note_tone}
                                                >
                                                    {order.note}
                                                </StatusBadge>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                tone={
                                                    orderStatusTones[
                                                        order.status
                                                    ] ?? 'muted'
                                                }
                                            >
                                                {order.status_label}
                                            </StatusBadge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                )}
            </div>
            <p className="text-xs text-muted-foreground">
                An order cannot close until unused material is returned. Draft →
                Released (reserve) → In progress (first issue) → Completed
                (output) → Closed (cost final).
            </p>
        </AppLayout>
    );
}

function Kpi({
    label,
    value,
    note,
    danger,
}: {
    label: string;
    value: string;
    note?: string;
    danger?: boolean;
}) {
    return (
        <div className="grid gap-1 rounded-md border border-border p-4">
            <p className="text-sm text-muted-foreground">{label}</p>
            <p
                className={
                    'text-2xl font-semibold tabular-nums' +
                    (danger ? ' text-red-700 dark:text-red-300' : '')
                }
            >
                {value}
            </p>
            {note && <p className="text-xs text-muted-foreground">{note}</p>}
        </div>
    );
}
