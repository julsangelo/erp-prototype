import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmButton, numCell } from '@/components/inventory/shared';
import {
    currencySymbol,
    InfoCard,
    InfoRow,
    Notice,
    ReasonButton,
    Total,
} from '@/components/purchasing/invoice-parts';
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
import { invoiceStatusTones, matchTones } from '@/lib/supplier-invoices';
import { show as memoShow } from '@/routes/purchasing/debit-memos';
import { index as exceptions } from '@/routes/purchasing/exceptions';
import {
    cancel,
    edit,
    index,
    match,
    post,
    voidMethod,
} from '@/routes/purchasing/invoices';
import { show as orderShow } from '@/routes/purchasing/orders';
import { show as supplierShow } from '@/routes/purchasing/suppliers';
import type { SupplierInvoiceShowProps } from '@/types/supplier-invoices';
import { formatDate } from '../format';

export default function SupplierInvoiceShow({
    invoice,
    can,
}: SupplierInvoiceShowProps) {
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const symbol = currencySymbol(invoice.currency);
    const showPrices = invoice.totals.total !== null;

    function act(route: { url: string; method: 'post' }) {
        router.visit(route.url, {
            method: route.method,
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    }

    return (
        <AppLayout
            title={invoice.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Supplier invoices', href: index().url },
                { label: invoice.number },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight tabular-nums">
                            {invoice.number}
                        </h1>
                        <StatusBadge tone={invoiceStatusTones[invoice.status]}>
                            {invoice.status_label}
                        </StatusBadge>
                        {invoice.exception_type &&
                            invoice.status !== 'posted' &&
                            invoice.status !== 'voided' && (
                                <StatusBadge
                                    tone={matchTones[invoice.exception_type]}
                                >
                                    {invoice.exception_label}
                                </StatusBadge>
                            )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Supplier invoice{' '}
                        <span className="font-mono">
                            {invoice.supplier_invoice_no}
                        </span>{' '}
                        · {invoice.supplier?.name ?? '—'} · dated{' '}
                        {formatDate(invoice.invoice_date)}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {can.cancel && (
                        <ReasonButton
                            id="cancel-reason"
                            label="Cancel invoice"
                            title={'Cancel ' + invoice.number + '?'}
                            description="The invoice stays on record as voided. Nothing was posted, so no journal is written."
                            route={cancel(invoice.id)}
                            variant="destructive"
                        />
                    )}
                    {can.void && (
                        <ReasonButton
                            id="void-reason"
                            label="Void"
                            title={
                                'Void posted invoice ' + invoice.number + '?'
                            }
                            description="Writes a reversing journal, gives the invoiced quantity back to the purchase order and reopens billing."
                            route={voidMethod(invoice.id)}
                            variant="destructive"
                        />
                    )}
                    {can.update && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={edit(invoice.id).url}>Edit</Link>
                        </Button>
                    )}
                    {can.match && (
                        <Button
                            size="sm"
                            variant={
                                invoice.status === 'draft'
                                    ? 'default'
                                    : 'outline'
                            }
                            disabled={busy}
                            onClick={() => act(match(invoice.id))}
                        >
                            {invoice.status === 'draft'
                                ? 'Match to PO'
                                : 'Match again'}
                        </Button>
                    )}
                    {(invoice.status === 'exception' ||
                        invoice.status === 'on_hold') && (
                        <Button asChild size="sm" variant="outline">
                            <Link
                                href={
                                    exceptions({
                                        query: { invoice: invoice.id },
                                    }).url
                                }
                            >
                                Resolve exception
                            </Link>
                        </Button>
                    )}
                    {can.post && (
                        <ConfirmButton
                            label="Post invoice"
                            title={'Post ' + invoice.number + '?'}
                            description={
                                'Posts Dr GRNI, Dr input VAT and any price variance / Cr accounts payable' +
                                (invoice.totals.total === null
                                    ? ''
                                    : ' for ' + symbol + invoice.totals.total) +
                                '. A posted invoice can only be voided.'
                            }
                            disabled={busy}
                            onConfirm={() => act(post(invoice.id))}
                        />
                    )}
                </div>
            </div>

            {errors.document && (
                <p
                    role="alert"
                    className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                >
                    {errors.document}
                </p>
            )}

            {invoice.status === 'exception' && (
                <Notice tone="danger" title="Does not match the purchase order">
                    {invoice.lines
                        .map((line) => line.detail)
                        .filter(Boolean)
                        .join(' · ')}
                    . It waits on the matching exceptions list for a decision.
                </Notice>
            )}
            {invoice.status === 'on_hold' && (
                <Notice tone="warning" title="On hold">
                    {invoice.hold_reason ?? 'No reason given'}
                    {invoice.resolution ? ' · ' + invoice.resolution : ''}
                </Notice>
            )}
            {invoice.resolution && invoice.status !== 'on_hold' && (
                <Notice tone="info" title={invoice.resolution}>
                    {invoice.resolved_by ? 'By ' + invoice.resolved_by : ''}
                    {invoice.resolved_at
                        ? ' on ' + formatDate(invoice.resolved_at)
                        : ''}
                    .
                </Notice>
            )}
            {invoice.status === 'voided' && (
                <Notice tone="danger" title="Voided">
                    {invoice.void_reason}
                    {invoice.voided_by ? ' · by ' + invoice.voided_by : ''}
                    {invoice.voided_at
                        ? ' on ' + formatDate(invoice.voided_at)
                        : ''}
                </Notice>
            )}

            <div className="grid gap-4 lg:grid-cols-3">
                <InfoCard title="Supplier">
                    <InfoRow label="Name">
                        {invoice.supplier ? (
                            <Link
                                href={supplierShow(invoice.supplier.id).url}
                                className="hover:underline"
                            >
                                {invoice.supplier.name}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </InfoRow>
                    <InfoRow label="TIN">
                        <span className="tabular-nums">
                            {invoice.supplier?.tin ?? '—'}
                        </span>
                    </InfoRow>
                    <InfoRow label="Matching">{invoice.match_mode}</InfoRow>
                    <InfoRow label="Purchase orders">
                        <span className="flex flex-wrap gap-x-2">
                            {invoice.orders.map((order) => (
                                <Link
                                    key={order.id}
                                    href={orderShow(order.id).url}
                                    className="tabular-nums hover:underline"
                                >
                                    {order.number}
                                </Link>
                            ))}
                        </span>
                    </InfoRow>
                </InfoCard>
                <InfoCard title="Invoice">
                    <InfoRow label="Supplier inv. no.">
                        <span className="font-mono">
                            {invoice.supplier_invoice_no}
                        </span>
                    </InfoRow>
                    <InfoRow label="Invoice date">
                        {formatDate(invoice.invoice_date)}
                    </InfoRow>
                    <InfoRow label="Due">
                        {formatDate(invoice.due_date)}
                    </InfoRow>
                    <InfoRow label="Currency">
                        {invoice.currency}
                        {invoice.currency !== 'PHP'
                            ? ' @ ' + invoice.fx_rate
                            : ''}
                    </InfoRow>
                    <InfoRow label="Recorded by">
                        {invoice.created_by ?? '—'}
                    </InfoRow>
                    {invoice.posted_at && (
                        <InfoRow label="Posted">
                            {formatDate(invoice.posted_at)}
                            {invoice.posted_by ? ' · ' + invoice.posted_by : ''}
                        </InfoRow>
                    )}
                    {invoice.notes && (
                        <InfoRow label="Notes">{invoice.notes}</InfoRow>
                    )}
                </InfoCard>
                <InfoCard title="Totals">
                    <dl className="grid gap-1.5 text-sm">
                        <Total label="Net of VAT" symbol={symbol}>
                            {invoice.totals.subtotal}
                        </Total>
                        <Total label="VAT 12%" symbol={symbol}>
                            {invoice.totals.vat}
                        </Total>
                        <Total label="Total incl. VAT" symbol={symbol} strong>
                            {invoice.totals.total}
                        </Total>
                        <Total label="Less EWT" symbol={symbol} minus>
                            {invoice.totals.ewt}
                        </Total>
                        <Total label="Net payable" symbol={symbol} strong>
                            {invoice.totals.net_payable}
                        </Total>
                        {invoice.totals.total_php !== null && (
                            <Total label="Total in pesos">
                                {invoice.totals.total_php}
                            </Total>
                        )}
                    </dl>
                    <p className="text-xs text-muted-foreground">
                        EWT is withheld when paying and is not posted with the
                        invoice.
                    </p>
                </InfoCard>
            </div>

            <section aria-label="Invoice lines" className="grid gap-2">
                <h2 className="text-[15px] font-semibold">Lines</h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">PO line</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Ordered
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Received
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Billed
                                </TableHead>
                                {showPrices && (
                                    <>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            PO price
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Invoice price
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Amount
                                        </TableHead>
                                    </>
                                )}
                                <TableHead scope="col">Tax</TableHead>
                                <TableHead scope="col">Match</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {invoice.lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>
                                        <span className="block font-medium">
                                            {line.label}
                                        </span>
                                        <span className="text-xs text-muted-foreground tabular-nums">
                                            {line.order?.number ?? '—'}
                                            {line.billed
                                                ? ' · ' + line.billed
                                                : ''}
                                        </span>
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.qty_ordered}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.qty_received}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.qty} {line.unit}
                                    </TableCell>
                                    {showPrices && (
                                        <>
                                            <TableCell className={numCell}>
                                                {line.po_price ?? '—'}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.unit_price ?? '—'}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.amount ?? '—'}
                                            </TableCell>
                                        </>
                                    )}
                                    <TableCell className="text-xs text-muted-foreground">
                                        {line.vat_type}
                                        {line.ewt ? ' · EWT ' + line.ewt : ''}
                                    </TableCell>
                                    <TableCell>
                                        {line.match_status ? (
                                            <StatusBadge
                                                tone={
                                                    matchTones[
                                                        line.match_status
                                                    ]
                                                }
                                            >
                                                {line.match_label}
                                            </StatusBadge>
                                        ) : (
                                            <span className="text-muted-foreground">
                                                Not matched
                                            </span>
                                        )}
                                        {line.detail && (
                                            <span className="mt-1 block text-xs text-muted-foreground">
                                                {line.detail}
                                            </span>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            {invoice.debit_memos.length > 0 && (
                <InfoCard title="Debit memos">
                    {invoice.debit_memos.map((memo) => (
                        <InfoRow key={memo.id} label={memo.status_label}>
                            <Link
                                href={memoShow(memo.id).url}
                                className="font-medium tabular-nums hover:underline"
                            >
                                {memo.number}
                            </Link>
                            {memo.total !== null
                                ? ' · ' + symbol + memo.total + ' incl. VAT'
                                : ''}
                        </InfoRow>
                    ))}
                </InfoCard>
            )}

            {invoice.journal.length > 0 && (
                <section aria-label="Journal" className="grid gap-2">
                    <h2 className="text-[15px] font-semibold">
                        Journal (pesos)
                    </h2>
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Date</TableHead>
                                    <TableHead scope="col">Debit</TableHead>
                                    <TableHead scope="col">Credit</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Amount
                                    </TableHead>
                                    <TableHead scope="col">Memo</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {invoice.journal.map((entry) => (
                                    <TableRow key={entry.id}>
                                        <TableCell className="tabular-nums">
                                            {formatDate(entry.date)}
                                        </TableCell>
                                        <TableCell className="tabular-nums">
                                            {entry.debit}
                                        </TableCell>
                                        <TableCell className="tabular-nums">
                                            {entry.credit}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {entry.amount}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {entry.memo}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </section>
            )}
        </AppLayout>
    );
}
