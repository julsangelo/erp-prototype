import { Link, router } from '@inertiajs/react';
import { ConfirmButton } from '@/components/inventory/shared';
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
import { agreementTones } from '@/lib/sourcing';
import { activate, close, edit, index } from '@/routes/purchasing/agreements';
import { show as orderShow } from '@/routes/purchasing/orders';
import type { AgreementShowProps } from '@/types/sourcing';
import { formatDate } from '../format';
import ReasonForm from '../reason-form';

export default function AgreementShow({
    agreement,
    can,
    activity,
}: AgreementShowProps) {
    return (
        <AppLayout
            title={agreement.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Blanket agreements', href: index().url },
                { label: agreement.number },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        {agreement.number}
                    </h1>
                    <p className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <StatusBadge tone={agreementTones[agreement.status]}>
                            {agreement.status_label}
                        </StatusBadge>
                        {agreement.supplier?.name} ·{' '}
                        {formatDate(agreement.valid_from)} –{' '}
                        {formatDate(agreement.valid_to)} · {agreement.currency}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {can.edit && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={edit(agreement.id).url}>Edit</Link>
                        </Button>
                    )}
                    {can.activate && (
                        <ConfirmButton
                            label="Activate"
                            title={'Activate ' + agreement.number + '?'}
                            description="The prices and quantities can no longer be edited. Purchase orders can then call the agreement off."
                            onConfirm={() =>
                                router.post(
                                    activate(agreement.id).url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        />
                    )}
                </div>
            </div>

            {agreement.close_reason && (
                <p className="rounded-md border border-border px-4 py-3 text-sm">
                    Closed: {agreement.close_reason}
                </p>
            )}
            {agreement.notes && <p className="text-sm">{agreement.notes}</p>}

            <section aria-label="Terms" className="grid gap-2">
                <h2 className="text-lg font-semibold">Terms</h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Item</TableHead>
                                {can.view_prices && (
                                    <TableHead
                                        scope="col"
                                        className="text-right"
                                    >
                                        Price
                                    </TableHead>
                                )}
                                <TableHead scope="col" className="text-right">
                                    Agreed
                                </TableHead>
                                <TableHead scope="col" className="text-right">
                                    Called off
                                </TableHead>
                                <TableHead scope="col" className="text-right">
                                    Remaining
                                </TableHead>
                                <TableHead scope="col" className="text-right">
                                    Min call-off
                                </TableHead>
                                <TableHead scope="col" className="text-right">
                                    Over-run
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {agreement.lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>{line.item}</TableCell>
                                    {can.view_prices && (
                                        <TableCell className="text-right tabular-nums">
                                            {line.unit_price === null
                                                ? '—'
                                                : '₱' +
                                                  line.unit_price +
                                                  '/' +
                                                  line.uom}
                                        </TableCell>
                                    )}
                                    <TableCell className="text-right tabular-nums">
                                        {line.qty_agreed} {line.uom}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {line.qty_called_off} {line.uom}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {line.remaining} {line.uom}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {line.min_call_off_qty ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {line.overrun_pct}%
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            <section aria-label="Call-offs" className="grid gap-2">
                <h2 className="text-lg font-semibold">Call-offs</h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">PO</TableHead>
                                <TableHead scope="col">Date</TableHead>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col" className="text-right">
                                    Qty
                                </TableHead>
                                <TableHead scope="col">Expected</TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {agreement.call_offs.map((row, position) => (
                                <TableRow key={position}>
                                    <TableCell>
                                        <Link
                                            href={orderShow(row.order_id).url}
                                            className="tabular-nums hover:underline"
                                        >
                                            {row.order_number}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {formatDate(row.order_date)}
                                    </TableCell>
                                    <TableCell>{row.item}</TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {row.qty} {row.uom}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {formatDate(row.expected_date)}
                                    </TableCell>
                                    <TableCell>{row.status_label}</TableCell>
                                </TableRow>
                            ))}
                            {agreement.call_offs.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No call-offs yet. Pick the agreement on
                                        a stock line of a purchase order.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </section>

            {can.close && (
                <section aria-label="Close" className="grid gap-2">
                    <h2 className="text-lg font-semibold">
                        Close this agreement
                    </h2>
                    <ReasonForm
                        label="Reason for closing"
                        action={close(agreement.id)}
                        buttonLabel="Close agreement"
                    />
                </section>
            )}

            <section aria-label="Activity" className="grid gap-2">
                <h2 className="text-lg font-semibold">Activity</h2>
                <ul className="grid gap-1 text-sm">
                    {activity.map((entry, position) => (
                        <li key={position} className="text-muted-foreground">
                            <span className="tabular-nums">
                                {entry.at
                                    ? formatDate(entry.at.slice(0, 10))
                                    : ''}
                            </span>{' '}
                            {entry.user}: {entry.description}
                        </li>
                    ))}
                </ul>
            </section>
        </AppLayout>
    );
}
