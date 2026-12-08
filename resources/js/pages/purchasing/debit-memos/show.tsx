import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmButton, numCell } from '@/components/inventory/shared';
import {
    currencySymbol,
    InfoCard,
    InfoRow,
    Total,
} from '@/components/purchasing/invoice-parts';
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
import { debitMemoTones } from '@/lib/supplier-invoices';
import { index, post } from '@/routes/purchasing/debit-memos';
import { show as invoiceShow } from '@/routes/purchasing/invoices';
import { show as supplierShow } from '@/routes/purchasing/suppliers';
import type { DebitMemoShowProps } from '@/types/supplier-invoices';
import { formatDate } from '../format';

export default function DebitMemoShow({ memo, can }: DebitMemoShowProps) {
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const symbol = currencySymbol(memo.currency);

    return (
        <AppLayout
            title={memo.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Debit memos', href: index().url },
                { label: memo.number },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight tabular-nums">
                            {memo.number}
                        </h1>
                        <StatusBadge tone={debitMemoTones[memo.status]}>
                            {memo.status_label}
                        </StatusBadge>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {memo.source} · {memo.supplier?.name ?? '—'}
                    </p>
                </div>
                {can.post && (
                    <ConfirmButton
                        label="Post debit memo"
                        title={'Post ' + memo.number + '?'}
                        description={
                            memo.invoice
                                ? 'The invoice was already posted at the PO price, so posting issues the claim to the supplier without a journal.'
                                : 'Posts Dr accounts payable / Cr GRNI and input VAT.'
                        }
                        disabled={busy}
                        onConfirm={() =>
                            router.visit(post(memo.id).url, {
                                method: 'post',
                                preserveScroll: true,
                                onStart: () => setBusy(true),
                                onFinish: () => setBusy(false),
                            })
                        }
                    />
                )}
            </div>

            {errors.document && (
                <p role="alert" className="text-sm text-destructive">
                    {errors.document}
                </p>
            )}

            <div className="grid gap-4 lg:grid-cols-3">
                <InfoCard title="Supplier">
                    <InfoRow label="Name">
                        {memo.supplier ? (
                            <Link
                                href={supplierShow(memo.supplier.id).url}
                                className="hover:underline"
                            >
                                {memo.supplier.name}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </InfoRow>
                    <InfoRow label="TIN">{memo.supplier?.tin ?? '—'}</InfoRow>
                    {memo.invoice && (
                        <InfoRow label="Invoice">
                            <Link
                                href={invoiceShow(memo.invoice.id).url}
                                className="tabular-nums hover:underline"
                            >
                                {memo.invoice.number}
                            </Link>{' '}
                            <span className="font-mono text-xs text-muted-foreground">
                                {memo.invoice.supplier_invoice_no}
                            </span>
                        </InfoRow>
                    )}
                </InfoCard>
                <InfoCard title="Memo">
                    <InfoRow label="Reason">{memo.reason}</InfoRow>
                    <InfoRow label="Raised">
                        {formatDate(memo.created_at)}
                        {memo.created_by ? ' · ' + memo.created_by : ''}
                    </InfoRow>
                    {memo.posted_at && (
                        <InfoRow label="Posted">
                            {formatDate(memo.posted_at)}
                            {memo.posted_by ? ' · ' + memo.posted_by : ''}
                        </InfoRow>
                    )}
                    {memo.currency !== 'PHP' && (
                        <InfoRow label="Currency">
                            {memo.currency} @ {memo.fx_rate}
                        </InfoRow>
                    )}
                </InfoCard>
                <InfoCard title="Amount">
                    <dl className="grid gap-1.5 text-sm">
                        <Total label="Net of VAT" symbol={symbol}>
                            {memo.amount}
                        </Total>
                        <Total label="VAT" symbol={symbol}>
                            {memo.vat_amount}
                        </Total>
                        <Total label="Total" symbol={symbol} strong>
                            {memo.total}
                        </Total>
                    </dl>
                    <p className="text-xs text-muted-foreground">
                        Accounts payable marks it applied when it is offset
                        against a payment.
                    </p>
                </InfoCard>
            </div>

            {memo.journal.length > 0 && (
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
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {memo.journal.map((entry) => (
                                    <TableRow key={entry.id}>
                                        <TableCell className="tabular-nums">
                                            {formatDate(entry.date)}
                                        </TableCell>
                                        <TableCell>{entry.debit}</TableCell>
                                        <TableCell>{entry.credit}</TableCell>
                                        <TableCell className={numCell}>
                                            {entry.amount}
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
