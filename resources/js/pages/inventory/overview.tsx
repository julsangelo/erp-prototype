import { Link } from '@inertiajs/react';
import type { ReactNode } from 'react';
import { numCell, PageHeader } from '@/components/inventory/shared';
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
import { money, qty } from '@/lib/inventory-format';
import { useCan } from '@/lib/permissions';
import { show as showDocument } from '@/routes/inventory/documents';
import { index as items, show as showItem } from '@/routes/inventory/items';
import { index as movements } from '@/routes/inventory/movements';
import { index as documents } from '@/routes/inventory/documents';
import type { Overview } from '@/types/inventory';

function Kpi({
    label,
    value,
    note,
}: {
    label: string;
    value: ReactNode;
    note?: ReactNode;
}) {
    return (
        <div className="grid content-start gap-1 rounded-lg border border-border p-4">
            <p className="text-xs text-muted-foreground">{label}</p>
            <p className="text-2xl font-semibold tabular-nums">{value}</p>
            {note && <p className="text-xs text-muted-foreground">{note}</p>}
        </div>
    );
}

export default function InventoryOverview({
    kpis,
    belowReorder,
    expiring,
    recentMoves,
}: Overview) {
    const can = useCan();

    return (
        <AppLayout
            title="Inventory overview"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Overview' }]}
            actions={
                can('inventory.documents.create') ? (
                    <Button asChild size="sm">
                        <Link href={documents().url}>Stock documents</Link>
                    </Button>
                ) : undefined
            }
        >
            <PageHeader
                title="Inventory overview"
                subtitle="Stock value, items to reorder and recent movements."
            />

            <section
                aria-label="Key figures"
                className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-3"
            >
                <Kpi
                    label="Inventory value"
                    value={money(kpis.inventory_value)}
                    note={
                        kpis.value_by_class
                            ? kpis.value_by_class
                                  .map((row) => row.label + ' ' + row.value)
                                  .join(' · ')
                            : undefined
                    }
                />
                <Kpi
                    label="Below reorder point"
                    value={kpis.below_reorder_count}
                    note="Items under their minimum"
                />
                {expiring && (
                    <Kpi
                        label="Lots expiring soon"
                        value={kpis.expiring_lots_count}
                        note={
                            kpis.expiring_value
                                ? 'Value at risk ' + kpis.expiring_value
                                : undefined
                        }
                    />
                )}
                <Kpi
                    label="Awaiting approval"
                    value={kpis.awaiting_approval_count}
                    note="Adjustments, scrap and opening balances"
                />
            </section>

            <div className="grid gap-6 xl:grid-cols-2">
                <section aria-labelledby="below-reorder" className="grid gap-2">
                    <div className="flex items-center justify-between">
                        <h2
                            id="below-reorder"
                            className="text-[15px] font-semibold"
                        >
                            Below reorder point
                        </h2>
                        <Button asChild variant="ghost" size="sm">
                            <Link href={items().url}>All items</Link>
                        </Button>
                    </div>
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        On hand
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Min
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Suggested
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {belowReorder.map((row) => (
                                    <TableRow key={row.id}>
                                        <TableCell>
                                            <Link
                                                href={showItem(row.id).url}
                                                className="font-medium hover:underline"
                                            >
                                                {row.name}
                                            </Link>
                                            <span className="ml-2 font-mono text-xs text-muted-foreground">
                                                {row.sku}
                                            </span>
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            <span className="text-destructive">
                                                {qty(row.on_hand)}
                                            </span>{' '}
                                            {row.uom}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {qty(row.min_qty)}
                                        </TableCell>
                                        <TableCell
                                            className={
                                                numCell + ' font-semibold'
                                            }
                                        >
                                            {qty(row.suggested)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {belowReorder.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={4}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            Nothing is below its reorder point.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                </section>

                {expiring && (
                    <section aria-labelledby="expiring" className="grid gap-2">
                        <h2 id="expiring" className="text-[15px] font-semibold">
                            Expiring lots
                        </h2>
                        <div className="min-w-0 rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        <TableHead scope="col">Lot</TableHead>
                                        <TableHead scope="col">Item</TableHead>
                                        <TableHead scope="col">
                                            Expires
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Qty
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {expiring.map((row) => (
                                        <TableRow key={row.lot_no + row.item}>
                                            <TableCell className="font-mono text-xs">
                                                {row.lot_no}
                                            </TableCell>
                                            <TableCell>{row.item}</TableCell>
                                            <TableCell>
                                                {row.expiry_date}{' '}
                                                <StatusBadge
                                                    tone={
                                                        row.days_left <= 7
                                                            ? 'danger'
                                                            : 'warning'
                                                    }
                                                >
                                                    {row.days_left} d
                                                </StatusBadge>
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {qty(row.qty)} {row.uom}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {expiring.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={4}
                                                className="py-8 text-center text-muted-foreground"
                                            >
                                                No lots are close to expiry.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </div>
                    </section>
                )}
            </div>

            <section aria-labelledby="recent-moves" className="grid gap-2">
                <div className="flex items-center justify-between">
                    <h2 id="recent-moves" className="text-[15px] font-semibold">
                        Recent movements
                    </h2>
                    <Button asChild variant="ghost" size="sm">
                        <Link href={movements().url}>Open stock ledger</Link>
                    </Button>
                </div>
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Date</TableHead>
                                <TableHead scope="col">Document</TableHead>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Route</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                <TableHead scope="col">By</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {recentMoves.map((move, position) => (
                                <TableRow key={position}>
                                    <TableCell>{move.posted_at}</TableCell>
                                    <TableCell>
                                        <Link
                                            href={
                                                showDocument(move.document_id)
                                                    .url
                                            }
                                            className="font-mono text-xs hover:underline"
                                        >
                                            {move.document_number}
                                        </Link>
                                        <span className="ml-2 text-xs text-muted-foreground">
                                            {move.type_label}
                                        </span>
                                    </TableCell>
                                    <TableCell>{move.item}</TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {move.route}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {move.qty}
                                    </TableCell>
                                    <TableCell>{move.by}</TableCell>
                                </TableRow>
                            ))}
                            {recentMoves.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No stock movements yet.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </section>
        </AppLayout>
    );
}
