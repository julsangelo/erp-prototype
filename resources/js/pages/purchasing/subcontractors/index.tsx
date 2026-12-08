import { Link, router } from '@inertiajs/react';
import {
    Kpi,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { show as productionOrderShow } from '@/routes/manufacturing/orders';
import { show as orderShow } from '@/routes/purchasing/orders';
import { index } from '@/routes/purchasing/subcontractors';

type StockRow = {
    location: string;
    item: string;
    lot: string | null;
    qty: string;
    value: string | null;
};

type OrderRow = {
    location: string;
    purchase_order_id: number | null;
    purchase_order: string | null;
    line_no: number | null;
    production_order_id: number;
    production_order: string;
    item: string;
    qty: string;
    status: 'open' | 'return';
};

type Props = {
    filters: { location: number | null };
    locations: { id: number; label: string }[];
    summary: {
        value: string | null;
        locations: number;
        open_lines: number;
        to_return: number;
    };
    stock: StockRow[];
    orders: OrderRow[];
    /** Locations with more open subcontract orders than the page reads. */
    more: { location: string; count: number }[];
    can: { view_values: boolean; view_production_orders: boolean };
};

export default function SubcontractorStock({
    filters,
    locations,
    summary,
    stock,
    orders,
    more,
    can,
}: Props) {
    return (
        <AppLayout
            title="At subcontractors"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'At subcontractors' },
            ]}
        >
            <PageHeader
                title="Stock at subcontractors"
                subtitle="Components we own that sit at a subcontractor, by location and order."
            />

            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                {can.view_values && (
                    <Kpi
                        label="Value at subcontractors"
                        value={'₱' + (summary.value ?? '0.00')}
                        note={
                            summary.locations +
                            (summary.locations === 1
                                ? ' location'
                                : ' locations')
                        }
                    />
                )}
                <Kpi
                    label="Open subcontract lines"
                    value={summary.open_lines}
                />
                <Kpi
                    label="To return or write off"
                    value={summary.to_return}
                    note="order finished with components left"
                    tone={summary.to_return > 0 ? 'danger' : undefined}
                />
            </div>

            <div className="grid w-72 gap-1">
                <span className="text-xs text-muted-foreground">
                    Subcontractor
                </span>
                <SelectBox
                    label="Subcontractor"
                    className="h-10"
                    value={
                        filters.location === null
                            ? 'all'
                            : String(filters.location)
                    }
                    onChange={(value) =>
                        router.get(
                            index({
                                query: {
                                    location:
                                        value === 'all' ? undefined : value,
                                },
                            }).url,
                            {},
                            { preserveScroll: true },
                        )
                    }
                    options={[
                        { value: 'all', label: 'All subcontractors' },
                        ...locations.map((location) => ({
                            value: String(location.id),
                            label: location.label,
                        })),
                    ]}
                />
            </div>

            <section aria-labelledby="sub-stock" className="grid gap-2">
                <h2 id="sub-stock" className="text-[15px] font-semibold">
                    Stock by item
                </h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Location</TableHead>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Lot</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                {can.view_values && (
                                    <TableHead scope="col" className={numCell}>
                                        Value (₱)
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {stock.map((row, index) => (
                                <TableRow
                                    key={
                                        row.location +
                                        row.item +
                                        (row.lot ?? '') +
                                        index
                                    }
                                >
                                    <TableCell className="font-mono text-xs">
                                        {row.location}
                                    </TableCell>
                                    <TableCell>{row.item}</TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {row.lot ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.qty}
                                    </TableCell>
                                    {can.view_values && (
                                        <TableCell className={numCell}>
                                            {row.value}
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                            {stock.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={can.view_values ? 5 : 4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        Nothing is at a subcontractor.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </section>

            <section aria-labelledby="sub-orders" className="grid gap-2">
                <h2 id="sub-orders" className="text-[15px] font-semibold">
                    Subcontract orders with components there
                </h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Location</TableHead>
                                <TableHead scope="col">
                                    Purchase order
                                </TableHead>
                                <TableHead scope="col">
                                    Production order
                                </TableHead>
                                <TableHead scope="col">Component</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    At subcontractor
                                </TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {orders.map((row, index) => (
                                <TableRow
                                    key={row.production_order_id + '-' + index}
                                >
                                    <TableCell className="font-mono text-xs">
                                        {row.location}
                                    </TableCell>
                                    <TableCell>
                                        {row.purchase_order_id ? (
                                            <Link
                                                href={
                                                    orderShow(
                                                        row.purchase_order_id,
                                                    ).url
                                                }
                                                className="hover:underline"
                                            >
                                                {row.purchase_order}
                                                {row.line_no
                                                    ? ' · line ' + row.line_no
                                                    : ''}
                                            </Link>
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {can.view_production_orders ? (
                                            <Link
                                                href={
                                                    productionOrderShow(
                                                        row.production_order_id,
                                                    ).url
                                                }
                                                className="font-mono text-xs hover:underline"
                                            >
                                                {row.production_order}
                                            </Link>
                                        ) : (
                                            <span className="font-mono text-xs">
                                                {row.production_order}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>{row.item}</TableCell>
                                    <TableCell className={numCell}>
                                        {row.qty}
                                    </TableCell>
                                    <TableCell>
                                        {row.status === 'return' ? (
                                            <StatusBadge tone="danger">
                                                Return or write off
                                            </StatusBadge>
                                        ) : (
                                            <StatusBadge tone="info">
                                                Open order
                                            </StatusBadge>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {orders.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No subcontract order has components at a
                                        subcontractor.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
                {more.map((note) => (
                    <p
                        key={note.location}
                        className="text-sm text-muted-foreground"
                    >
                        {note.location}: the oldest open subcontract orders are
                        listed; {note.count} more{' '}
                        {note.count === 1 ? 'order is' : 'orders are'} not shown
                        here. Close finished orders to see them.
                    </p>
                ))}
            </section>

            <ul className="grid list-disc gap-1 pl-5 text-sm text-muted-foreground">
                <li>
                    Stock here is ours: it is in stock valuation and the BIR
                    inventory list, marked “at subcontractor”.
                </li>
                <li>
                    It is never available for picking, reservations or
                    replenishment.
                </li>
                <li>
                    A subcontract purchase order cannot close while its
                    components are still here: return or write them off from the
                    purchase order.
                </li>
            </ul>
        </AppLayout>
    );
}
