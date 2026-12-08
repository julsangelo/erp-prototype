import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    FieldError,
    fieldStyle,
    numCell,
    PageHeader,
    PageNav,
    TabBar,
} from '@/components/inventory/shared';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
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
import { dayMonth } from '@/lib/purchase-orders';
import { show as documentShow } from '@/routes/inventory/documents';
import {
    billed,
    exportMethod,
    index,
    photo,
} from '@/routes/purchasing/dropship';
import { show as orderShow } from '@/routes/purchasing/orders';
import type { DropshipIndexProps, DropshipListRow } from '@/types/dropship';

export default function DropshipDeliveries({
    status,
    counts,
    deliveries,
    can,
}: DropshipIndexProps) {
    const link = (patch: { status?: string; page?: number }) =>
        index({
            query: {
                status:
                    (patch.status ?? status) === 'open'
                        ? undefined
                        : (patch.status ?? status),
                page: patch.page,
            },
        }).url;
    const open = status === 'open';
    const columns = 7 + (can.view_prices ? 1 : 0) + 1;

    return (
        <AppLayout
            title="Drop-ship deliveries not yet billed"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Drop-ship deliveries' },
            ]}
        >
            <PageHeader
                title="Drop-ship deliveries not yet billed"
                subtitle="Supplier deliveries made straight to customers. Their cost sits in drop-ship clearing until the customer is invoiced: mark a delivery billed, then book Dr cost of sales / Cr drop-ship clearing by journal."
                actions={
                    open && deliveries.total > 0 ? (
                        <Button asChild variant="outline" size="sm">
                            <a href={exportMethod().url}>Export CSV</a>
                        </Button>
                    ) : undefined
                }
            />

            <TabBar
                label="Billing"
                value={status}
                tabs={[
                    {
                        key: 'open',
                        label: 'Not yet billed',
                        count: counts.open,
                    },
                    { key: 'billed', label: 'Billed', count: counts.billed },
                ]}
                onChange={(key) =>
                    router.get(
                        link({ status: key }),
                        {},
                        { preserveScroll: true },
                    )
                }
            />

            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Delivered</TableHead>
                            <TableHead scope="col">Purchase order</TableHead>
                            <TableHead scope="col">Customer</TableHead>
                            <TableHead scope="col">Customer ref</TableHead>
                            <TableHead scope="col">Supplier DR</TableHead>
                            <TableHead scope="col">Document</TableHead>
                            <TableHead scope="col">Items</TableHead>
                            {can.view_prices && (
                                <TableHead scope="col" className={numCell}>
                                    Clearing (₱)
                                </TableHead>
                            )}
                            <TableHead scope="col">
                                {open ? (
                                    <span className="sr-only">Actions</span>
                                ) : (
                                    'Billed'
                                )}
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {deliveries.data.map((row) => (
                            <TableRow key={row.id}>
                                <TableCell className="align-top tabular-nums">
                                    {dayMonth(row.delivered_on)}
                                </TableCell>
                                <TableCell className="align-top">
                                    {row.order ? (
                                        <Link
                                            href={orderShow(row.order.id).url}
                                            className="font-medium tabular-nums hover:underline"
                                        >
                                            {row.order.number}
                                        </Link>
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                                <TableCell className="align-top">
                                    {row.customer ?? '—'}
                                </TableCell>
                                <TableCell className="align-top">
                                    {row.customer_ref ?? '—'}
                                </TableCell>
                                <TableCell className="align-top">
                                    <p>{row.supplier_dr_no}</p>
                                    <p className="text-xs text-muted-foreground">
                                        Received by {row.received_by_name}
                                    </p>
                                    {row.has_photo && (
                                        <a
                                            href={photo(row.id).url}
                                            target="_blank"
                                            rel="noreferrer"
                                            className="text-xs underline"
                                        >
                                            Proof of delivery
                                        </a>
                                    )}
                                </TableCell>
                                <TableCell className="align-top tabular-nums">
                                    {row.document ? (
                                        <Link
                                            href={
                                                documentShow(row.document.id)
                                                    .url
                                            }
                                            className="hover:underline"
                                        >
                                            {row.document.number}
                                        </Link>
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                                <TableCell className="min-w-48 align-top">
                                    <ul className="grid gap-0.5">
                                        {row.items.map((item, at) => (
                                            <li key={at}>
                                                {item.item} · {item.qty}{' '}
                                                {item.unit}
                                                {item.lot_no
                                                    ? ' · lot ' + item.lot_no
                                                    : ''}
                                            </li>
                                        ))}
                                    </ul>
                                </TableCell>
                                {can.view_prices && (
                                    <TableCell
                                        className={numCell + ' align-top'}
                                    >
                                        {row.clearing ?? '—'}
                                        {row.returned && (
                                            <p className="text-xs text-muted-foreground">
                                                {row.amount} less {row.returned}{' '}
                                                returned
                                            </p>
                                        )}
                                    </TableCell>
                                )}
                                <TableCell className="align-top">
                                    {row.billed ? (
                                        <span className="text-sm">
                                            {row.billed.reference ?? '—'}
                                            <span className="block text-xs text-muted-foreground">
                                                {dayMonth(
                                                    row.billed.at.slice(0, 10),
                                                )}
                                                {row.billed.by
                                                    ? ' · ' + row.billed.by
                                                    : ''}
                                            </span>
                                        </span>
                                    ) : (
                                        can.mark_billed && (
                                            <MarkBilledButton row={row} />
                                        )
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                        {deliveries.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={columns}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    {open
                                        ? 'Every confirmed drop-ship delivery is billed.'
                                        : 'No delivery is marked billed yet.'}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <PageNav
                data={deliveries}
                noun="deliveries"
                href={(page) => link({ page })}
            />
        </AppLayout>
    );
}

function MarkBilledButton({ row }: { row: DropshipListRow }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ billed_reference: '' });
    const errors = form.errors as Record<string, string | undefined>;

    if (row.own) {
        return (
            <span className="text-xs text-muted-foreground">
                You confirmed this delivery; someone else marks it billed.
            </span>
        );
    }

    return (
        <AlertDialog
            open={open}
            onOpenChange={(next) => {
                if (!form.processing) {
                    setOpen(next);
                }
            }}
        >
            <AlertDialogTrigger asChild>
                <Button variant="outline" size="sm">
                    Mark billed
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        Mark {row.document?.number ?? 'this delivery'} billed?
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        This only records that {row.customer ?? 'the customer'}{' '}
                        was invoiced. Book Dr cost of sales / Cr drop-ship
                        clearing for it by journal.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div className="grid gap-1.5">
                    <Label htmlFor={'billed-reference-' + row.id}>
                        Customer invoice or billing reference
                    </Label>
                    <Input
                        id={'billed-reference-' + row.id}
                        className={fieldStyle}
                        value={form.data.billed_reference}
                        maxLength={100}
                        aria-invalid={Boolean(errors.billed_reference)}
                        onChange={(event) =>
                            form.setData('billed_reference', event.target.value)
                        }
                    />
                    <FieldError
                        message={errors.billed_reference ?? errors.document}
                    />
                </div>
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={form.processing}>
                        Not yet
                    </AlertDialogCancel>
                    <Button
                        disabled={form.processing}
                        onClick={() =>
                            form.submit(billed(row.id), {
                                preserveScroll: true,
                                onSuccess: () => setOpen(false),
                            })
                        }
                    >
                        Mark billed
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
