import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    cleanQuery,
    ConfirmButton,
    lotStatusTones,
    numCell,
    PageHeader,
    PageNav,
    TabBar,
} from '@/components/inventory/shared';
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
import { show as showDocument } from '@/routes/inventory/documents';
import { index, recall, trace } from '@/routes/inventory/lots';
import type { Paginator } from '@/types/inventory';

type LotRow = {
    id: number;
    lot_no: string;
    item: string;
    sku: string;
    mfg_date: string | null;
    expiry_date: string | null;
    on_hand: string;
    qc_status: string;
};

type SerialRow = {
    id: number;
    serial_no: string;
    item: string;
    sku: string;
    lot: string | null;
    status: string;
};

type TraceRow = {
    document_id: number;
    number: string;
    type_label: string;
    date: string;
    qty: string;
    item?: string;
    lot?: string | null;
    lot_status?: string | null;
    supplier_lot?: string | null;
    partner?: string | null;
    route?: string;
    source?: string;
};

type Selected = {
    id: number;
    lot_no: string;
    item: string;
    mfg_date: string | null;
    expiry_date: string | null;
    qc_status: string;
    trace: {
        backward: TraceRow[];
        made_by: TraceRow[];
        forward: TraceRow[];
        on_hand: { location: string; qty: string }[];
        blocked_components: string[];
        customers: string[];
    };
};

const statusLabel = (status: string) =>
    status.charAt(0).toUpperCase() + status.slice(1).replace('_', ' ');

function TraceCard({ row, children }: { row: TraceRow; children?: string }) {
    return (
        <div className="grid gap-0.5 rounded-md border border-border p-3 text-sm">
            <div className="flex items-center justify-between gap-2">
                <Link
                    href={showDocument(row.document_id).url}
                    className="font-mono text-xs hover:underline"
                >
                    {row.number}
                </Link>
                {row.lot_status && (
                    <StatusBadge
                        tone={lotStatusTones[row.lot_status] ?? 'muted'}
                    >
                        {statusLabel(row.lot_status)}
                    </StatusBadge>
                )}
            </div>
            <p>
                {row.type_label} · {row.qty} · {row.date}
            </p>
            {children && (
                <p className="text-xs text-muted-foreground">{children}</p>
            )}
        </div>
    );
}

export default function LotsIndex({
    tab,
    filters,
    tabCounts,
    lots,
    serials,
    selected,
    canRecall,
    lotsEnabled,
}: {
    tab: 'lots' | 'serials';
    filters: { search: string; page: number };
    tabCounts: { lots: number; serials: number };
    lots: Paginator<LotRow>;
    serials: Paginator<SerialRow> | null;
    selected: Selected | null;
    canRecall: boolean;
    lotsEnabled: boolean;
}) {
    const [search, setSearch] = useState(filters.search);

    function find(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        router.get(index({ query: cleanQuery({ tab, search }) }).url);
    }

    return (
        <AppLayout
            title="Lots & serials"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Lots & serials' }]}
        >
            <PageHeader
                title="Lots & serials"
                subtitle="Every lot with its dates and QC status, traced back to suppliers and forward to customers."
            />
            <div className="flex flex-wrap items-end justify-between gap-3">
                <TabBar<'lots' | 'serials'>
                    label="Lots and serials"
                    value={tab}
                    tabs={[
                        ...(lotsEnabled
                            ? [
                                  {
                                      key: 'lots' as const,
                                      label: 'Lots',
                                      count: tabCounts.lots,
                                  },
                              ]
                            : []),
                        {
                            key: 'serials',
                            label: 'Serials',
                            count: tabCounts.serials,
                        },
                    ]}
                    onChange={(key) =>
                        router.get(index({ query: { tab: key } }).url)
                    }
                />
                <form onSubmit={find} className="flex gap-2">
                    <Input
                        aria-label="Search"
                        placeholder="Lot, item or supplier lot…"
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                        className="h-9 w-64"
                    />
                    <Button type="submit" size="sm" variant="outline">
                        Search
                    </Button>
                </form>
            </div>
            {tab === 'serials' && serials ? (
                <>
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Serial</TableHead>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col">Lot</TableHead>
                                    <TableHead scope="col">Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {serials.data.map((serial) => (
                                    <TableRow key={serial.id}>
                                        <TableCell className="font-mono text-xs">
                                            {serial.serial_no}
                                        </TableCell>
                                        <TableCell>
                                            {serial.item}
                                            <span className="ml-2 font-mono text-xs text-muted-foreground">
                                                {serial.sku}
                                            </span>
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {serial.lot ?? '—'}
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                tone={
                                                    serial.status === 'in_stock'
                                                        ? 'success'
                                                        : 'muted'
                                                }
                                            >
                                                {serial.status === 'in_stock'
                                                    ? 'In stock'
                                                    : 'Out'}
                                            </StatusBadge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {serials.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No serial numbers yet.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                    <PageNav
                        data={serials}
                        noun="serials"
                        href={(page) =>
                            index({
                                query: cleanQuery({
                                    tab,
                                    search: filters.search,
                                    page,
                                }),
                            }).url
                        }
                    />
                </>
            ) : (
                <div className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_minmax(0,1.2fr)]">
                    <div className="grid content-start gap-3">
                        <div className="min-w-0 rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        <TableHead scope="col">Lot</TableHead>
                                        <TableHead scope="col">Item</TableHead>
                                        <TableHead scope="col">
                                            Mfg / expiry
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            On hand
                                        </TableHead>
                                        <TableHead scope="col">QC</TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {lots.data.map((lot) => (
                                        <TableRow
                                            key={lot.id}
                                            className={
                                                lot.id === selected?.id
                                                    ? 'bg-muted/50'
                                                    : undefined
                                            }
                                        >
                                            <TableCell>
                                                <Link
                                                    href={
                                                        index({
                                                            query: cleanQuery({
                                                                search: filters.search,
                                                                page: filters.page,
                                                                lot: lot.id,
                                                            }),
                                                        }).url
                                                    }
                                                    preserveScroll
                                                    className="font-mono text-xs hover:underline"
                                                >
                                                    {lot.lot_no}
                                                </Link>
                                            </TableCell>
                                            <TableCell>{lot.item}</TableCell>
                                            <TableCell className="text-xs">
                                                {lot.mfg_date ?? '—'}
                                                <span className="block text-muted-foreground">
                                                    exp {lot.expiry_date ?? '—'}
                                                </span>
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {lot.on_hand}
                                            </TableCell>
                                            <TableCell>
                                                <StatusBadge
                                                    tone={
                                                        lotStatusTones[
                                                            lot.qc_status
                                                        ] ?? 'muted'
                                                    }
                                                >
                                                    {statusLabel(lot.qc_status)}
                                                </StatusBadge>
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {lots.data.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={5}
                                                className="py-8 text-center text-muted-foreground"
                                            >
                                                No lots yet.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </div>
                        <PageNav
                            data={lots}
                            noun="lots"
                            href={(page) =>
                                index({
                                    query: cleanQuery({
                                        search: filters.search,
                                        page,
                                    }),
                                }).url
                            }
                        />
                    </div>
                    {selected && (
                        <section
                            aria-label={'Trace of ' + selected.lot_no}
                            className="grid content-start gap-4 rounded-md border border-border p-4"
                        >
                            <div className="flex flex-wrap items-start justify-between gap-3">
                                <div>
                                    <h2 className="font-semibold">
                                        Trace · {selected.lot_no}
                                    </h2>
                                    <p className="text-sm text-muted-foreground">
                                        {selected.item} · mfg{' '}
                                        {selected.mfg_date ?? '—'} · expiry{' '}
                                        {selected.expiry_date ?? '—'}
                                    </p>
                                </div>
                                <div className="flex gap-2">
                                    <Button asChild size="sm" variant="outline">
                                        <a href={trace(selected.id).url}>
                                            Export trace CSV
                                        </a>
                                    </Button>
                                    {canRecall && (
                                        <ConfirmButton
                                            label="Start recall"
                                            variant="destructive"
                                            title={
                                                'Recall lot ' +
                                                selected.lot_no +
                                                '?'
                                            }
                                            description="Every remaining quantity of this lot, and of lots made from it, goes on hold (blocked). The customers who received it are listed."
                                            onConfirm={() =>
                                                router.post(recall(selected.id))
                                            }
                                        />
                                    )}
                                </div>
                            </div>
                            {selected.trace.blocked_components.length > 0 && (
                                <p className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300">
                                    {selected.trace.blocked_components.join(
                                        ', ',
                                    )}{' '}
                                    was blocked after this lot was made. Start a
                                    recall to hold every location and list each
                                    customer to contact.
                                </p>
                            )}
                            <div className="grid gap-4 lg:grid-cols-3">
                                <div className="grid content-start gap-2">
                                    <h3 className="text-xs text-muted-foreground">
                                        Backward · came from
                                    </h3>
                                    {selected.trace.backward.map(
                                        (row, position) => (
                                            <TraceCard key={position} row={row}>
                                                {[
                                                    row.lot &&
                                                    row.lot !== selected.lot_no
                                                        ? row.item +
                                                          ' · lot ' +
                                                          row.lot
                                                        : null,
                                                    row.partner,
                                                    row.supplier_lot
                                                        ? 'Supplier lot ' +
                                                          row.supplier_lot
                                                        : null,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </TraceCard>
                                        ),
                                    )}
                                    {selected.trace.backward.length === 0 && (
                                        <p className="text-sm text-muted-foreground">
                                            No receipts found.
                                        </p>
                                    )}
                                </div>
                                <div className="grid content-start gap-2">
                                    <h3 className="text-xs text-muted-foreground">
                                        Made by
                                    </h3>
                                    {selected.trace.made_by.map(
                                        (row, position) => (
                                            <TraceCard key={position} row={row}>
                                                {row.source}
                                            </TraceCard>
                                        ),
                                    )}
                                    {selected.trace.made_by.length === 0 && (
                                        <p className="text-sm text-muted-foreground">
                                            Not produced in-house.
                                        </p>
                                    )}
                                </div>
                                <div className="grid content-start gap-2">
                                    <h3 className="text-xs text-muted-foreground">
                                        Forward · went to
                                    </h3>
                                    {selected.trace.forward.map(
                                        (row, position) => (
                                            <TraceCard key={position} row={row}>
                                                {row.partner ?? row.route}
                                            </TraceCard>
                                        ),
                                    )}
                                    {selected.trace.on_hand.map((row) => (
                                        <div
                                            key={row.location}
                                            className="rounded-md border border-dashed border-border p-3 text-sm"
                                        >
                                            <span className="font-mono text-xs">
                                                {row.location}
                                            </span>{' '}
                                            · still on hand · {row.qty}
                                        </div>
                                    ))}
                                </div>
                            </div>
                            {selected.trace.customers.length > 0 && (
                                <p className="text-sm">
                                    Customers:{' '}
                                    {selected.trace.customers.join(', ')}
                                </p>
                            )}
                        </section>
                    )}
                </div>
            )}
        </AppLayout>
    );
}
