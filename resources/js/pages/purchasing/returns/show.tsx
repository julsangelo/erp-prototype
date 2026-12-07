import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { ConfirmButton, numCell } from '@/components/inventory/shared';
import {
    InfoCard,
    InfoRow,
    Notice,
    ReasonButton,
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
import { cn } from '@/lib/utils';
import { returnTones } from '@/lib/vendor-returns';
import { show as documentShow } from '@/routes/inventory/documents';
import { show as debitMemoShow } from '@/routes/purchasing/debit-memos';
import { show as orderShow } from '@/routes/purchasing/orders';
import {
    cancel,
    index,
    refunded,
    ship,
    submit,
} from '@/routes/purchasing/returns';
import type { VendorReturnShowProps } from '@/types/vendor-returns';
import { formatDate } from '../format';

export default function ReturnShow({
    return: vendorReturn,
    totals,
    debitMemos,
    stages,
    approval,
    can,
}: VendorReturnShowProps) {
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string | undefined>;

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
            title={vendorReturn.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Returns to vendor', href: index().url },
                { label: vendorReturn.number },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight tabular-nums">
                            {vendorReturn.number}
                        </h1>
                        <StatusBadge tone={returnTones[vendorReturn.status]}>
                            {vendorReturn.status_label}
                        </StatusBadge>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {vendorReturn.supplier ?? '—'} ·{' '}
                        {vendorReturn.settlement_label}: {vendorReturn.reason}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {can.cancel && (
                        <ReasonButton
                            id="cancel-return"
                            label="Cancel"
                            title={'Cancel ' + vendorReturn.number + '?'}
                            description="The qty goes back to what can be returned. This cannot be undone."
                            route={cancel(vendorReturn.id)}
                            submitLabel="Cancel return"
                            disabled={busy}
                        />
                    )}
                    {can.submit && (
                        <ConfirmButton
                            label="Submit for approval"
                            title={'Submit ' + vendorReturn.number + '?'}
                            description="You cannot approve a return you created or submitted."
                            disabled={busy}
                            onConfirm={() => act(submit(vendorReturn.id))}
                        />
                    )}
                    {can.ship && (
                        <ConfirmButton
                            label="Ship back"
                            title={'Ship back ' + vendorReturn.number + '?'}
                            description="Posts the stock move to the supplier and starts the settlement."
                            disabled={busy}
                            onConfirm={() => act(ship(vendorReturn.id))}
                        />
                    )}
                    {can.mark_refunded && (
                        <ConfirmButton
                            label="Mark refunded"
                            title="The supplier paid the refund back?"
                            description="Settles the return."
                            disabled={busy}
                            onConfirm={() => act(refunded(vendorReturn.id))}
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

            {vendorReturn.status !== 'cancelled' && (
                <ol
                    aria-label="Progress"
                    className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm"
                >
                    {stages.map((stage, position) => (
                        <li
                            key={stage.label}
                            aria-current={
                                stage.state === 'current' ? 'step' : undefined
                            }
                            className={cn(
                                'flex items-center gap-3',
                                stage.state === 'todo' &&
                                    'text-muted-foreground',
                                stage.state === 'current' && 'font-semibold',
                            )}
                        >
                            <span>
                                {position + 1} {stage.label}
                                {stage.state === 'done' ? ' ✓' : ''}
                            </span>
                            {position < stages.length - 1 && (
                                <span aria-hidden="true">—</span>
                            )}
                        </li>
                    ))}
                </ol>
            )}

            {vendorReturn.status === 'for_approval' && (
                <Notice tone="info" title="Waiting for approval">
                    An approver (not the person who created or submitted it)
                    decides it in the Approvals inbox.
                </Notice>
            )}

            {vendorReturn.status === 'cancelled' && (
                <Notice tone="danger" title="Cancelled">
                    {vendorReturn.cancel_reason ?? 'No reason given'}
                    {vendorReturn.cancelled_at
                        ? ' on ' + formatDate(vendorReturn.cancelled_at)
                        : ''}
                </Notice>
            )}

            <div className="grid gap-4 lg:grid-cols-3">
                <InfoCard title="Document chain">
                    <InfoRow label="Order">
                        {vendorReturn.order ? (
                            <Link
                                href={orderShow(vendorReturn.order.id).url}
                                className="tabular-nums hover:underline"
                            >
                                {vendorReturn.order.number}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </InfoRow>
                    <InfoRow label="Stock move">
                        {vendorReturn.document ? (
                            <Link
                                href={
                                    documentShow(vendorReturn.document.id).url
                                }
                                className="tabular-nums hover:underline"
                            >
                                {vendorReturn.document.number}
                            </Link>
                        ) : (
                            'Not shipped yet'
                        )}
                    </InfoRow>
                    {debitMemos.map((memo) => (
                        <InfoRow key={memo.id} label="Debit memo">
                            <Link
                                href={debitMemoShow(memo.id).url}
                                className="tabular-nums hover:underline"
                            >
                                {memo.number}
                            </Link>{' '}
                            <span className="text-muted-foreground">
                                {memo.status_label}
                                {memo.total === null ? '' : ' · ₱' + memo.total}
                            </span>
                        </InfoRow>
                    ))}
                </InfoCard>
                <InfoCard title="Return">
                    <InfoRow label="Settlement">
                        {vendorReturn.settlement_label}
                        <span className="block text-muted-foreground">
                            {vendorReturn.settlement_help}
                        </span>
                    </InfoRow>
                    <InfoRow label="Raised">
                        {formatDate(vendorReturn.created_at)}
                        {vendorReturn.created_by
                            ? ' · ' + vendorReturn.created_by
                            : ''}
                    </InfoRow>
                    {vendorReturn.approved_at && (
                        <InfoRow label="Approved">
                            {formatDate(vendorReturn.approved_at)}
                        </InfoRow>
                    )}
                    {vendorReturn.shipped_at && (
                        <InfoRow label="Shipped back">
                            {formatDate(vendorReturn.shipped_at)}
                        </InfoRow>
                    )}
                    {vendorReturn.settled_at && (
                        <InfoRow label="Settled">
                            {formatDate(vendorReturn.settled_at)}
                        </InfoRow>
                    )}
                </InfoCard>
                <InfoCard title="What the supplier owes">
                    <dl className="grid gap-1.5 text-sm">
                        <Total label="Goods">{totals?.net ?? null}</Total>
                        <Total label="VAT 12%">{totals?.vat ?? null}</Total>
                        <Total label="Total" strong>
                            {totals?.total ?? null}
                        </Total>
                    </dl>
                </InfoCard>
            </div>

            <section aria-label="Lines" className="grid gap-2">
                <h2 className="text-[15px] font-semibold">Lines</h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Lot</TableHead>
                                <TableHead scope="col">From</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                {totals && (
                                    <>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Unit cost
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Amount (₱)
                                        </TableHead>
                                    </>
                                )}
                                <TableHead scope="col">Reason</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {vendorReturn.lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>{line.item}</TableCell>
                                    <TableCell>{line.lot_no ?? '—'}</TableCell>
                                    <TableCell>{line.from}</TableCell>
                                    <TableCell className={numCell}>
                                        {line.qty} {line.unit}
                                    </TableCell>
                                    {totals && (
                                        <>
                                            <TableCell className={numCell}>
                                                {line.unit_cost}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.amount}
                                            </TableCell>
                                        </>
                                    )}
                                    <TableCell>{line.reason ?? '—'}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            {approval.length > 0 && (
                <section aria-label="Approval" className="grid gap-2">
                    <h2 className="text-[15px] font-semibold">Approval</h2>
                    <ol className="grid gap-1 text-sm">
                        {approval.map((step) => (
                            <li key={step.step}>
                                Step {step.step}
                                {step.role_name
                                    ? ' · ' + step.role_name
                                    : ''}:{' '}
                                {step.status_label}
                                {step.approver_name
                                    ? ' by ' + step.approver_name
                                    : ''}
                                {step.acted_at
                                    ? ' on ' + formatDate(step.acted_at)
                                    : ''}
                                {step.comment ? ' — ' + step.comment : ''}
                            </li>
                        ))}
                    </ol>
                </section>
            )}
        </AppLayout>
    );
}
