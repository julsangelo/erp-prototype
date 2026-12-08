import { Link, router } from '@inertiajs/react';
import type { ReactNode, SubmitEvent } from 'react';
import {
    numCell,
    PageHeader,
    PageNav,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { dayMonth, orderStatusTones } from '@/lib/purchase-orders';
import {
    create,
    exportMethod as exportCsv,
    index,
    show,
} from '@/routes/purchasing/orders';
import type { PurchaseOrderIndexProps } from '@/types/purchase-orders';

type Filters = PurchaseOrderIndexProps['filters'];

export default function PurchaseOrdersIndex({
    filters,
    statusTabs,
    canViewPrices,
    kpis,
    suppliers,
    lineTypes,
    orders,
}: PurchaseOrderIndexProps) {
    const can = useCan();
    const query = (patch: Partial<Filters>) => {
        const merged = { ...filters, ...patch };

        return {
            search: merged.search || undefined,
            status: merged.status === 'all' ? undefined : merged.status,
            supplier: merged.supplier ?? undefined,
            line_type: merged.line_type || undefined,
            per_page: merged.per_page,
            page: merged.page,
        };
    };
    const link = (patch: Partial<Filters>) =>
        index({ query: query(patch) }).url;
    const go = (patch: Partial<Filters>) =>
        router.get(link({ ...patch, page: 1 }), {}, { preserveScroll: true });

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const value = new FormData(event.currentTarget).get('search');
        go({ search: typeof value === 'string' ? value.trim() : '' });
    }

    return (
        <AppLayout
            title="Purchase orders"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase orders' },
            ]}
        >
            <PageHeader
                title="Purchase orders"
                subtitle="One purchase order for stock, non-stock, services and assets."
                actions={
                    <>
                        <Button asChild size="sm" variant="outline">
                            <a
                                href={
                                    exportCsv({
                                        query: {
                                            ...query({}),
                                            page: undefined,
                                        },
                                    }).url
                                }
                            >
                                Export CSV
                            </a>
                        </Button>
                        {can('purchasing.orders.create') && (
                            <Button asChild size="sm">
                                <Link href={create().url}>New PO</Link>
                            </Button>
                        )}
                    </>
                }
            />

            <section
                aria-label="Purchase order figures"
                className={
                    'grid gap-3 sm:grid-cols-2 ' +
                    (canViewPrices ? 'xl:grid-cols-4' : 'xl:grid-cols-3')
                }
            >
                <Kpi
                    label="Open POs"
                    value={String(kpis.open_count)}
                    hint={
                        kpis.open_value === null
                            ? 'approved, not yet billed'
                            : '₱' + kpis.open_value + ' not yet billed'
                    }
                />
                <Kpi
                    label="Waiting for approval"
                    value={String(kpis.waiting_count)}
                    hint={
                        kpis.oldest_waiting_days === null
                            ? 'nothing waiting'
                            : 'oldest ' +
                              kpis.oldest_waiting_days +
                              (kpis.oldest_waiting_days === 1
                                  ? ' day'
                                  : ' days')
                    }
                />
                <Kpi
                    label="Late deliveries"
                    value={String(kpis.late_count)}
                    hint="past expected date"
                    warn={kpis.late_count > 0}
                />
                {kpis.grni_value !== null && (
                    <Kpi
                        label="Received not billed (GRNI)"
                        value={'₱' + kpis.grni_value}
                        hint={
                            kpis.grni_count +
                            (kpis.grni_count === 1 ? ' PO' : ' POs')
                        }
                    />
                )}
            </section>

            <section aria-label="Purchase order list" className="grid gap-3">
                <form
                    onSubmit={search}
                    role="search"
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid min-w-60 flex-1 gap-1">
                        <Label htmlFor="po-search" className="sr-only">
                            Search purchase orders
                        </Label>
                        <Input
                            key={filters.search}
                            type="search"
                            id="po-search"
                            name="search"
                            placeholder="PO no., supplier, item or description…"
                            defaultValue={filters.search}
                            maxLength={100}
                            className="h-10"
                        />
                    </div>
                    <div className="w-52">
                        <SelectBox
                            label="Supplier"
                            className="h-10"
                            value={
                                filters.supplier === null
                                    ? 'all'
                                    : String(filters.supplier)
                            }
                            options={[
                                { value: 'all', label: 'All suppliers' },
                                ...suppliers.map((supplier) => ({
                                    value: String(supplier.id),
                                    label: supplier.name,
                                })),
                            ]}
                            onChange={(value) =>
                                go({
                                    supplier:
                                        value === 'all' ? null : Number(value),
                                })
                            }
                        />
                    </div>
                    <div className="w-44">
                        <SelectBox
                            label="Line type"
                            className="h-10"
                            value={filters.line_type || 'all'}
                            options={[
                                { value: 'all', label: 'All line types' },
                                ...lineTypes,
                            ]}
                            onChange={(value) =>
                                go({ line_type: value === 'all' ? '' : value })
                            }
                        />
                    </div>
                </form>

                <TabBar
                    label="Status"
                    value={filters.status}
                    tabs={statusTabs
                        .filter(
                            (tab) =>
                                tab.value === 'all' ||
                                tab.count > 0 ||
                                tab.value === filters.status,
                        )
                        .map((tab) => ({
                            key: tab.value,
                            label: tab.label,
                            count: tab.count,
                        }))}
                    onChange={(key) => go({ status: key })}
                />

                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">PO</TableHead>
                                <TableHead scope="col">Supplier</TableHead>
                                <TableHead scope="col">Ordered</TableHead>
                                <TableHead scope="col">Expected</TableHead>
                                <TableHead scope="col">Line types</TableHead>
                                {canViewPrices && (
                                    <TableHead scope="col" className={numCell}>
                                        Total incl. VAT (₱)
                                    </TableHead>
                                )}
                                <TableHead scope="col" className={numCell}>
                                    Received
                                </TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {orders.data.map((order) => (
                                <TableRow key={order.id}>
                                    <TableCell>
                                        <Link
                                            href={show(order.id).url}
                                            className="font-medium tabular-nums hover:underline"
                                        >
                                            {order.number}
                                        </Link>
                                        {order.revision > 1 && (
                                            <span className="ml-1.5 text-xs text-muted-foreground">
                                                Rev {order.revision}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>{order.supplier}</TableCell>
                                    <TableCell className="tabular-nums">
                                        {dayMonth(order.order_date)}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {dayMonth(order.expected_date)}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {order.line_types || '—'}
                                    </TableCell>
                                    {canViewPrices && (
                                        <TableCell className={numCell}>
                                            {order.total === null
                                                ? '—'
                                                : (order.currency !== 'PHP'
                                                      ? order.currency + ' '
                                                      : '') + order.total}
                                        </TableCell>
                                    )}
                                    <TableCell className={numCell}>
                                        {order.received ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            <StatusBadge
                                                tone={
                                                    orderStatusTones[
                                                        order.status
                                                    ]
                                                }
                                            >
                                                {order.status_label}
                                            </StatusBadge>
                                            {order.is_dropship && (
                                                <StatusBadge tone="info">
                                                    Drop-ship
                                                </StatusBadge>
                                            )}
                                            {order.pending_amendment && (
                                                <StatusBadge tone="warning">
                                                    Amendment pending
                                                </StatusBadge>
                                            )}
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {orders.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={canViewPrices ? 8 : 7}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search ||
                                        filters.supplier !== null ||
                                        filters.line_type ||
                                        filters.status !== 'all'
                                            ? 'No purchase orders match these filters.'
                                            : 'No purchase orders yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>

                <PageNav
                    data={orders}
                    noun="purchase orders"
                    href={(page) => link({ page })}
                />

                <p className="text-xs text-muted-foreground">
                    Posted POs are never edited. A change after Sent is an
                    amendment: a new revision that goes through approval again.
                </p>
            </section>
        </AppLayout>
    );
}

function Kpi({
    label,
    value,
    hint,
    warn,
}: {
    label: string;
    value: string;
    hint: ReactNode;
    warn?: boolean;
}) {
    return (
        <div className="grid gap-1 rounded-lg border border-border p-4">
            <p className="text-sm text-muted-foreground">{label}</p>
            <p
                className={
                    'text-2xl font-semibold tabular-nums ' +
                    (warn ? 'text-amber-700 dark:text-amber-300' : '')
                }
            >
                {value}
            </p>
            <p className="text-xs text-muted-foreground">{hint}</p>
        </div>
    );
}
