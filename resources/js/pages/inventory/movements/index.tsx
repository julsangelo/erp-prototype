import { Link } from '@inertiajs/react';
import { numCell, PageHeader, PageNav } from '@/components/inventory/shared';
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
import { money, qty } from '@/lib/inventory-format';
import { show } from '@/routes/inventory/documents';
import { index } from '@/routes/inventory/movements';
import type { MovementRow, Paginator } from '@/types/inventory';

export default function MovementsIndex({
    moves,
    filters,
}: {
    moves: Paginator<MovementRow>;
    filters?: Record<string, string | number | null>;
}) {
    const costs = moves.data.some((move) => move.unit_cost !== null);

    return (
        <AppLayout
            title="Stock ledger"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Stock ledger' }]}
        >
            <PageHeader
                title="Stock ledger"
                subtitle="Every posted movement, newest first. Entries are never edited; reversals appear as their own lines."
            />
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Date</TableHead>
                            <TableHead scope="col">Document</TableHead>
                            <TableHead scope="col">Item</TableHead>
                            <TableHead scope="col">Lot</TableHead>
                            <TableHead scope="col">From</TableHead>
                            <TableHead scope="col">To</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Qty
                            </TableHead>
                            {costs && (
                                <>
                                    <TableHead scope="col" className={numCell}>
                                        Unit cost
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Total
                                    </TableHead>
                                </>
                            )}
                            <TableHead scope="col">By</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {moves.data.map((move, position) => (
                            <TableRow
                                key={position}
                                className={
                                    move.is_reversal
                                        ? 'bg-destructive/5'
                                        : undefined
                                }
                            >
                                <TableCell>{move.posted_at}</TableCell>
                                <TableCell>
                                    <Link
                                        href={show(move.document_id).url}
                                        className="font-mono text-xs hover:underline"
                                    >
                                        {move.document_number}
                                    </Link>
                                    <span className="ml-2 text-xs text-muted-foreground">
                                        {move.type_label}
                                    </span>
                                    {move.is_reversal && (
                                        <StatusBadge
                                            tone="danger"
                                            className="ml-2"
                                        >
                                            Reversal
                                        </StatusBadge>
                                    )}
                                </TableCell>
                                <TableCell>
                                    {move.item}
                                    <span className="ml-2 font-mono text-xs text-muted-foreground">
                                        {move.sku}
                                    </span>
                                </TableCell>
                                <TableCell className="font-mono text-xs">
                                    {move.lot ?? '—'}
                                </TableCell>
                                <TableCell>{move.from}</TableCell>
                                <TableCell>{move.to}</TableCell>
                                <TableCell className={numCell}>
                                    {qty(move.qty)}
                                </TableCell>
                                {costs && (
                                    <>
                                        <TableCell className={numCell}>
                                            {money(move.unit_cost)}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {money(move.total_cost)}
                                        </TableCell>
                                    </>
                                )}
                                <TableCell>{move.by}</TableCell>
                            </TableRow>
                        ))}
                        {moves.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={10}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No stock movements yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <PageNav
                data={moves}
                noun="movements"
                href={(page) =>
                    index({
                        query: {
                            ...Object.fromEntries(
                                Object.entries(filters ?? {}).filter(
                                    ([key, value]) =>
                                        key !== 'page' &&
                                        value !== null &&
                                        value !== '',
                                ),
                            ),
                            page,
                        },
                    }).url
                }
            />
        </AppLayout>
    );
}
