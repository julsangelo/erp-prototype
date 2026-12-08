import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import {
    ConfirmButton,
    FieldError,
    numCell,
} from '@/components/inventory/shared';
import DropshipDeliveries from '@/components/purchasing/dropship-deliveries';
import {
    AcceptServiceButton,
    CloseOrderButton,
    ConfirmDeliveryButton,
} from '@/components/purchasing/receiving-dialogs';
import StatusBadge, { type StatusTone } from '@/components/status-badge';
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
import { documentStatusTones } from '@/lib/inventory-format';
import { useCan } from '@/lib/permissions';
import { landedCostTones } from '@/lib/landed-costs';
import { returnTones } from '@/lib/vendor-returns';
import { cn } from '@/lib/utils';
import { show as documentShow } from '@/routes/inventory/documents';
import { lineTypeTones, orderStatusTones } from '@/lib/purchase-orders';
import { debitMemoTones, invoiceStatusTones } from '@/lib/supplier-invoices';
import { show as debitMemoShow } from '@/routes/purchasing/debit-memos';
import { show as landedCostShow } from '@/routes/purchasing/landed-costs';
import {
    create as createInvoice,
    show as invoiceShow,
} from '@/routes/purchasing/invoices';
import { cancel, edit, index, send, submit } from '@/routes/purchasing/orders';
import { requestApproval as requestReceiptApproval } from '@/routes/purchasing/orders/receipts';
import { create as dropshipCreate } from '@/routes/purchasing/orders/dropship';
import { create as receiveCreate } from '@/routes/purchasing/orders/receive';
import {
    create as returnCreate,
    show as returnShow,
} from '@/routes/purchasing/returns';
import { show as agreementShow } from '@/routes/purchasing/agreements';
import { show as requestShow } from '@/routes/purchasing/requests';
import { show as rfqShow } from '@/routes/purchasing/rfqs';
import { show as supplierShow } from '@/routes/purchasing/suppliers';
import type { PurchaseOrderShowProps } from '@/types/purchase-orders';
import { formatDate } from '../format';

const overReceiptTones: Record<string, StatusTone> = {
    for_approval: 'warning',
    approved: 'success',
    rejected: 'danger',
};

const overReceiptLabels: Record<string, string> = {
    for_approval: 'awaiting approval',
    approved: 'approved',
    rejected: 'rejected',
};

const receiptNotes = [
    ['Stock', 'receipt posts a stock move and Dr Inventory / Cr GRNI.'],
    [
        'Non-stock',
        'receipt confirms delivery, Dr expense account / Cr GRNI, no stock.',
    ],
    ['Service', 'an acceptance (who, when, % done) replaces the receipt.'],
    [
        'Asset',
        'confirming delivery posts Dr asset clearing / Cr GRNI; the asset register comes later.',
    ],
] as const;

export default function PurchaseOrderShow({
    order,
    steps,
    nextStep,
    approval,
    rejection,
    pendingAmendment,
    revisions,
    activity,
    receiving,
    billing,
    returns,
    landedCosts,
    can,
}: PurchaseOrderShowProps) {
    const { purchasing } = usePage().props;
    const features = purchasing?.features;
    const [busy, setBusy] = useState(false);
    const allowed = useCan();
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const symbol = order.currency === 'PHP' ? '₱' : order.currency + ' ';
    const hasStock = order.lines.some((line) => line.line_type === 'stock');
    const receiveActions =
        receiving.can.receive ||
        receiving.can.confirm_delivery ||
        receiving.can.accept_service ||
        Boolean(receiving.dropship?.can_confirm);
    const nextRevision =
        Math.max(order.revision, ...revisions.map((row) => row.revision)) + 1;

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
            title={order.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase orders', href: index().url },
                { label: order.number },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight tabular-nums">
                            {order.number}
                        </h1>
                        <StatusBadge tone={orderStatusTones[order.status]}>
                            {order.status_label}
                        </StatusBadge>
                        {pendingAmendment && (
                            <StatusBadge tone="warning">
                                Rev {pendingAmendment.revision} for approval
                            </StatusBadge>
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {order.supplier?.name ?? '—'} · ordered{' '}
                        {formatDate(order.order_date)} · Rev {order.revision}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => window.print()}
                    >
                        Print
                    </Button>
                    {can.cancel && <CancelButton orderId={order.id} />}
                    {receiving.can.close && (
                        <CloseOrderButton orderId={order.id} />
                    )}
                    {can.update && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={edit(order.id).url}>Edit</Link>
                        </Button>
                    )}
                    {can.submit && (
                        <ConfirmButton
                            label="Submit for approval"
                            title={'Submit ' + order.number + '?'}
                            description={
                                'The order goes through the approval matrix' +
                                (order.totals.total === null
                                    ? ''
                                    : ' for ₱' + order.totals.total) +
                                '. You cannot edit it while it waits; you cannot approve it yourself.'
                            }
                            disabled={busy}
                            onConfirm={() => act(submit(order.id))}
                        />
                    )}
                    {can.send && (
                        <ConfirmButton
                            label="Mark as sent"
                            title={'Send ' + order.number + ' to the supplier?'}
                            description="After sending, the order can only change through an amendment that is approved again."
                            disabled={busy}
                            onConfirm={() => act(send(order.id))}
                        />
                    )}
                    {allowed('purchasing.orders.create') &&
                        ['sent', 'partially_received', 'received'].includes(
                            order.status,
                        ) && (
                            <Button asChild variant="outline" size="sm">
                                <Link
                                    href={
                                        createInvoice({
                                            query: { orders: [order.id] },
                                        }).url
                                    }
                                >
                                    Record supplier invoice
                                </Link>
                            </Button>
                        )}
                    {returns.can_create && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={returnCreate(order.id).url}>
                                Return to vendor
                            </Link>
                        </Button>
                    )}
                    {can.amend && (
                        <Button asChild size="sm">
                            <Link href={edit(order.id).url}>
                                Amend (Rev {nextRevision})
                            </Link>
                        </Button>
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

            {order.status !== 'cancelled' && (
                <ol
                    aria-label="Purchase order progress"
                    className="flex flex-wrap items-center gap-x-2 gap-y-2 text-sm"
                >
                    {steps.map((step, position) => (
                        <li
                            key={step.status}
                            aria-current={
                                step.state === 'current' ? 'step' : undefined
                            }
                            className="flex items-center gap-2"
                        >
                            <span
                                className={cn(
                                    'flex size-6 items-center justify-center rounded-full border text-xs tabular-nums',
                                    step.state === 'done' &&
                                        'border-primary bg-primary text-primary-foreground',
                                    step.state === 'current' &&
                                        'border-primary font-semibold',
                                    step.state === 'upcoming' &&
                                        'border-border text-muted-foreground',
                                )}
                            >
                                {step.state === 'done' ? '✓' : position + 1}
                            </span>
                            <span
                                className={
                                    step.state === 'upcoming'
                                        ? 'text-muted-foreground'
                                        : step.state === 'current'
                                          ? 'font-semibold'
                                          : ''
                                }
                            >
                                {step.label}
                            </span>
                            {position < steps.length - 1 && (
                                <span
                                    aria-hidden="true"
                                    className="text-muted-foreground"
                                >
                                    —
                                </span>
                            )}
                        </li>
                    ))}
                </ol>
            )}

            <div className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-muted/40 px-4 py-3">
                <p className="text-sm">{nextStep}</p>
                {receiveActions && (
                    <div className="flex flex-wrap items-center gap-2">
                        {receiving.can.accept_service && (
                            <AcceptServiceButton
                                orderId={order.id}
                                lines={receiving.service_lines}
                            />
                        )}
                        {receiving.can.confirm_delivery && (
                            <ConfirmDeliveryButton
                                orderId={order.id}
                                lines={receiving.delivery_lines}
                            />
                        )}
                        {receiving.can.receive && (
                            <Button asChild size="sm">
                                <Link href={receiveCreate(order.id).url}>
                                    Receive goods
                                </Link>
                            </Button>
                        )}
                        {receiving.dropship?.can_confirm && (
                            <Button asChild size="sm">
                                <Link href={dropshipCreate(order.id).url}>
                                    Confirm delivery
                                </Link>
                            </Button>
                        )}
                    </div>
                )}
            </div>

            {receiving.dropship &&
                receiving.dropship.confirmations.length > 0 && (
                    <DropshipDeliveries
                        confirmations={receiving.dropship.confirmations}
                        viewPrices={can.view_prices}
                    />
                )}

            {rejection && (
                <Notice tone="danger" title="Returned to draft">
                    Rejected by {rejection.by ?? 'an approver'}
                    {rejection.at
                        ? ' on ' + formatDate(rejection.at)
                        : ''}:{' '}
                    {rejection.comment ?? 'no comment'}
                </Notice>
            )}

            {order.status === 'cancelled' && (
                <Notice tone="danger" title="Cancelled">
                    {order.void_reason}
                    {order.cancelled_by ? ' · by ' + order.cancelled_by : ''}
                    {order.cancelled_at
                        ? ' on ' + formatDate(order.cancelled_at)
                        : ''}
                </Notice>
            )}

            {receiving.closed && (
                <Notice tone="warning" title="Closed">
                    {receiving.closed.reason ?? 'No reason given'}
                    {receiving.closed.by ? ' · by ' + receiving.closed.by : ''}
                    {' on ' + formatDate(receiving.closed.at)}. The remaining
                    qty is no longer expected.
                </Notice>
            )}

            {pendingAmendment && (
                <Notice
                    tone="warning"
                    title={
                        'Amendment Rev ' +
                        pendingAmendment.revision +
                        ' waiting for approval'
                    }
                >
                    {[
                        pendingAmendment.current_total !== null &&
                        pendingAmendment.new_total !== null
                            ? 'Total ₱' +
                              pendingAmendment.current_total +
                              ' → ₱' +
                              pendingAmendment.new_total
                            : null,
                        pendingAmendment.changes.length > 0
                            ? pendingAmendment.changes.join('; ')
                            : null,
                        pendingAmendment.change_note
                            ? '“' + pendingAmendment.change_note + '”'
                            : null,
                        pendingAmendment.created_by
                            ? 'requested by ' + pendingAmendment.created_by
                            : null,
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                    . The order below stays as approved until then.
                </Notice>
            )}

            <section
                aria-label="Document chain"
                className="flex flex-wrap items-center gap-2 text-sm"
            >
                {order.rfq && (
                    <>
                        <Link
                            href={rfqShow(order.rfq.id).url}
                            className="hover:underline"
                        >
                            <ChainItem
                                label={order.rfq.number}
                                value="Quotation request"
                            />
                        </Link>
                        <span
                            aria-hidden="true"
                            className="text-muted-foreground"
                        >
                            →
                        </span>
                    </>
                )}
                {order.agreements.map((agreement) => (
                    <Link
                        key={agreement.id}
                        href={agreementShow(agreement.id).url}
                        className="hover:underline"
                    >
                        <ChainItem
                            label={agreement.number}
                            value="Blanket agreement"
                        />
                    </Link>
                ))}
                {order.requests.length === 0 ? (
                    <ChainItem label="Purchase request" value="—" />
                ) : (
                    order.requests.map((source) => (
                        <Link
                            key={source.id}
                            href={requestShow(source.id)}
                            className="hover:underline"
                        >
                            <ChainItem
                                label={source.number}
                                value="Purchase request"
                            />
                        </Link>
                    ))
                )}
                <span aria-hidden="true" className="text-muted-foreground">
                    →
                </span>
                <ChainItem
                    label={order.number}
                    value={
                        'Rev ' +
                        order.revision +
                        (order.sent_at
                            ? ' · sent ' + formatDate(order.sent_at)
                            : ' · ' + order.status_label.toLowerCase())
                    }
                    current
                />
                <span aria-hidden="true" className="text-muted-foreground">
                    →
                </span>
                {receiving.receipts.length === 0 &&
                receiving.acceptances.length === 0 &&
                receiving.deliveries.length === 0 ? (
                    <ChainItem label="Goods receipt" value="Not yet" />
                ) : (
                    <>
                        {receiving.receipts.map((receipt) => (
                            <Link
                                key={receipt.id}
                                href={documentShow(receipt.id).url}
                                className="hover:underline"
                            >
                                <ChainItem
                                    label={receipt.number}
                                    value={
                                        receipt.line_count +
                                        (receipt.line_count === 1
                                            ? ' line · '
                                            : ' lines · ') +
                                        (receipt.reversed
                                            ? 'reversed'
                                            : receipt.status_label.toLowerCase()) +
                                        (receipt.over_receipt === 'for_approval'
                                            ? ' · over-receipt awaiting approval'
                                            : '')
                                    }
                                />
                            </Link>
                        ))}
                        {receiving.deliveries.length > 0 && (
                            <ChainItem
                                label="Deliveries"
                                value={
                                    receiving.deliveries.length +
                                    ' confirmed, no stock move'
                                }
                            />
                        )}
                        {receiving.acceptances.length > 0 && (
                            <ChainItem
                                label="Service acceptance"
                                value={
                                    receiving.acceptances.length +
                                    (receiving.acceptances.length === 1
                                        ? ' acceptance'
                                        : ' acceptances')
                                }
                            />
                        )}
                    </>
                )}
                <span aria-hidden="true" className="text-muted-foreground">
                    →
                </span>
                <ChainItem
                    label="Supplier invoice"
                    value={'Not yet · ' + order.match_mode_label + ' match'}
                />
            </section>

            <div className="grid gap-4 lg:grid-cols-2">
                <InfoCard title="Supplier">
                    <Row label="Name">
                        {order.supplier ? (
                            <Link
                                href={supplierShow(order.supplier.id).url}
                                className="hover:underline"
                            >
                                {order.supplier.name}
                            </Link>
                        ) : (
                            '—'
                        )}
                    </Row>
                    <Row label="TIN">
                        {order.supplier?.tin ?? '—'} ·{' '}
                        {order.supplier?.vat_status_label}
                    </Row>
                    <Row label="Terms">
                        {order.payment_terms_days} days · {order.currency}
                    </Row>
                    <Row label="Matching">
                        {order.supplier?.matching ?? order.match_mode_label}
                    </Row>
                </InfoCard>
                <InfoCard title="Delivery">
                    {!order.dropship && (
                        <Row label="Ship to">{order.ship_to ?? '—'}</Row>
                    )}
                    <Row label="Expected">
                        {formatDate(order.expected_date)}
                    </Row>
                    <Row label="Department">{order.department ?? '—'}</Row>
                    <Row label="Buyer">{order.buyer_name ?? '—'}</Row>
                </InfoCard>
                {features?.multi_currency && (
                    <InfoCard title="Currency">
                        <Row label="Currency">
                            {order.currency === 'PHP'
                                ? 'PHP'
                                : order.currency + ' @ ' + order.fx_rate}
                        </Row>
                        <p className="text-xs text-muted-foreground">
                            Rate locked at receipt; payment difference to FX
                            gain/loss.
                        </p>
                    </InfoCard>
                )}
                {features?.dropship && order.dropship && (
                    <InfoCard title="Deliver to customer">
                        <Row label="Customer">
                            {order.dropship.customer_name ?? '—'}
                        </Row>
                        <Row label="Contact">
                            {order.dropship.contact ?? '—'}
                        </Row>
                        <Row label="Phone">{order.dropship.phone ?? '—'}</Row>
                        <Row label="Address">
                            <span className="whitespace-pre-line">
                                {order.dropship.address ?? '—'}
                            </span>
                        </Row>
                        <Row label="Customer PO">
                            {order.dropship.customer_ref ?? '—'}
                        </Row>
                    </InfoCard>
                )}
                {features?.blanket_agreements && (
                    <PlaceholderCard
                        title="Call-off"
                        text="Price and remaining qty come from the agreement. Blanket agreements arrive in a later phase."
                    />
                )}
                {features?.subcontracting && (
                    <PlaceholderCard
                        title="Components to send"
                        text="Transfer to the subcontractor's location before receipt. Subcontracting arrives in a later phase."
                    />
                )}
            </div>

            <section aria-labelledby="po-lines" className="grid gap-2">
                <h2 id="po-lines" className="text-[15px] font-semibold">
                    Lines
                </h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Type</TableHead>
                                <TableHead scope="col">
                                    Item / description
                                </TableHead>
                                <TableHead scope="col">Deliver to</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Unit price
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Amount (
                                    {order.currency === 'PHP'
                                        ? '₱'
                                        : order.currency}
                                    )
                                </TableHead>
                                <TableHead scope="col">VAT</TableHead>
                                <TableHead scope="col">EWT</TableHead>
                                <TableHead scope="col">Receipt</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {order.lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>
                                        <span
                                            className={cn(
                                                'inline-flex rounded-full border px-2 py-0.5 text-xs font-medium whitespace-nowrap',
                                                lineTypeTones[line.line_type],
                                            )}
                                        >
                                            {line.line_type_label}
                                        </span>
                                    </TableCell>
                                    <TableCell>
                                        <p className="font-medium">
                                            {line.item ?? line.description}
                                        </p>
                                        {(line.detail ||
                                            (line.item &&
                                                !line.item.endsWith(
                                                    line.description,
                                                ))) && (
                                            <p className="text-xs text-muted-foreground">
                                                {[
                                                    line.item &&
                                                    !line.item.endsWith(
                                                        line.description,
                                                    )
                                                        ? line.description
                                                        : null,
                                                    line.detail,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ')}
                                            </p>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {line.deliver_to ?? '—'}
                                    </TableCell>
                                    <TableCell
                                        className={cn(
                                            numCell,
                                            'whitespace-nowrap',
                                        )}
                                    >
                                        {line.qty} {line.unit}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.unit_price ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.amount ?? '—'}
                                    </TableCell>
                                    <TableCell>{line.vat_type_label}</TableCell>
                                    <TableCell>{line.ewt ?? '—'}</TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {line.receipt}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {order.lines.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={9}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No lines yet. Edit the draft to add
                                        lines.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </section>

            {landedCosts.items.length > 0 && (
                <section
                    aria-labelledby="po-landed-costs"
                    className="grid gap-2 rounded-lg border border-border p-4"
                >
                    <h2
                        id="po-landed-costs"
                        className="text-[15px] font-semibold"
                    >
                        Import shipments and landed costs
                    </h2>
                    <ul className="grid gap-1.5 text-sm">
                        {landedCosts.items.map((item) => (
                            <li
                                key={item.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <Link
                                    href={landedCostShow(item.id).url}
                                    className="font-medium tabular-nums hover:underline"
                                >
                                    {item.number}
                                </Link>
                                <StatusBadge
                                    tone={landedCostTones[item.status]}
                                >
                                    {item.status_label}
                                </StatusBadge>
                                <span className="text-muted-foreground">
                                    {item.kind_label}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {returns.items.length > 0 && (
                <section
                    aria-labelledby="po-returns"
                    className="grid gap-2 rounded-lg border border-border p-4"
                >
                    <h2 id="po-returns" className="text-[15px] font-semibold">
                        Returns to vendor
                    </h2>
                    <ul className="grid gap-1.5 text-sm">
                        {returns.items.map((item) => (
                            <li
                                key={item.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <Link
                                    href={returnShow(item.id).url}
                                    className="font-medium tabular-nums hover:underline"
                                >
                                    {item.number}
                                </Link>
                                <StatusBadge tone={returnTones[item.status]}>
                                    {item.status_label}
                                </StatusBadge>
                                <span className="text-muted-foreground">
                                    {item.settlement_label}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {(receiving.receipts.length > 0 ||
                receiving.deliveries.length > 0 ||
                receiving.acceptances.length > 0) && (
                <section
                    aria-labelledby="po-receipts"
                    className="grid gap-2 rounded-lg border border-border p-4"
                >
                    <h2 id="po-receipts" className="text-[15px] font-semibold">
                        Receipts
                    </h2>
                    <ul className="grid gap-1.5 text-sm">
                        {receiving.receipts.map((receipt) => (
                            <li
                                key={'gr-' + receipt.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <Link
                                    href={documentShow(receipt.id).url}
                                    className="font-medium tabular-nums hover:underline"
                                >
                                    {receipt.number}
                                </Link>
                                <span className="text-muted-foreground">
                                    {formatDate(receipt.posting_date)}
                                </span>
                                <StatusBadge
                                    tone={
                                        documentStatusTones[receipt.status] ??
                                        'muted'
                                    }
                                >
                                    {receipt.reversed
                                        ? 'Reversed'
                                        : receipt.status_label}
                                </StatusBadge>
                                {receipt.over_receipt &&
                                    receipt.over_receipt !== 'cancelled' && (
                                        <StatusBadge
                                            tone={
                                                overReceiptTones[
                                                    receipt.over_receipt
                                                ]
                                            }
                                        >
                                            {'Over-receipt ' +
                                                overReceiptLabels[
                                                    receipt.over_receipt
                                                ]}
                                        </StatusBadge>
                                    )}
                                {receipt.can_request_approval && (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={busy}
                                        onClick={() =>
                                            act(
                                                requestReceiptApproval({
                                                    order: order.id,
                                                    document: receipt.id,
                                                }),
                                            )
                                        }
                                    >
                                        Request approval
                                    </Button>
                                )}
                                <span className="text-muted-foreground">
                                    {receipt.is_reversal
                                        ? 'reversal'
                                        : 'goods receipt'}{' '}
                                    · {receipt.line_count}{' '}
                                    {receipt.line_count === 1
                                        ? 'line'
                                        : 'lines'}
                                </span>
                            </li>
                        ))}
                        {receiving.deliveries.map((delivery) => (
                            <li
                                key={'dl-' + delivery.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <span className="font-medium">
                                    Delivery confirmed
                                </span>
                                <span className="text-muted-foreground">
                                    {formatDate(delivery.date)}
                                </span>
                                <span>
                                    {delivery.qty} · {delivery.line}
                                </span>
                                {delivery.by && (
                                    <span className="text-muted-foreground">
                                        · {delivery.by}
                                    </span>
                                )}
                                {delivery.note && (
                                    <span className="text-muted-foreground">
                                        “{delivery.note}”
                                    </span>
                                )}
                            </li>
                        ))}
                        {receiving.acceptances.map((acceptance) => (
                            <li
                                key={'sa-' + acceptance.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <span className="font-medium">
                                    Service accepted
                                </span>
                                <span className="text-muted-foreground">
                                    {formatDate(acceptance.date)}
                                </span>
                                <span>
                                    {acceptance.line} · +{acceptance.pct}% (
                                    {acceptance.cumulative_pct}% in total)
                                </span>
                                {acceptance.by && (
                                    <span className="text-muted-foreground">
                                        · {acceptance.by}
                                    </span>
                                )}
                                {acceptance.note && (
                                    <span className="text-muted-foreground">
                                        “{acceptance.note}”
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            {(billing.invoices.length > 0 ||
                billing.debit_memos.length > 0) && (
                <section
                    aria-labelledby="po-invoices"
                    className="grid gap-2 rounded-lg border border-border p-4"
                >
                    <h2 id="po-invoices" className="text-[15px] font-semibold">
                        Supplier invoices and debit memos
                    </h2>
                    <ul className="grid gap-1.5 text-sm">
                        {billing.invoices.map((invoice) => (
                            <li
                                key={'inv-' + invoice.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <Link
                                    href={invoiceShow(invoice.id).url}
                                    className="font-medium tabular-nums hover:underline"
                                >
                                    {invoice.number}
                                </Link>
                                <span className="text-muted-foreground">
                                    {invoice.supplier_invoice_no} ·{' '}
                                    {formatDate(invoice.invoice_date)}
                                </span>
                                <StatusBadge
                                    tone={invoiceStatusTones[invoice.status]}
                                >
                                    {invoice.status_label}
                                </StatusBadge>
                                {invoice.total !== null && (
                                    <span className="tabular-nums">
                                        {invoice.currency} {invoice.total}
                                    </span>
                                )}
                            </li>
                        ))}
                        {billing.debit_memos.map((memo) => (
                            <li
                                key={'dm-' + memo.id}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <Link
                                    href={debitMemoShow(memo.id).url}
                                    className="font-medium tabular-nums hover:underline"
                                >
                                    {memo.number}
                                </Link>
                                <span className="text-muted-foreground">
                                    debit memo
                                    {memo.invoice_number
                                        ? ' for ' + memo.invoice_number
                                        : ''}
                                </span>
                                <StatusBadge tone={debitMemoTones[memo.status]}>
                                    {memo.status_label}
                                </StatusBadge>
                                {memo.total !== null && (
                                    <span className="tabular-nums">
                                        {memo.currency} {memo.total}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </section>
            )}

            <div className="grid gap-4 lg:grid-cols-[1fr_22rem]">
                <section
                    aria-labelledby="receipt-notes"
                    className="grid content-start gap-2 rounded-lg border border-border p-4"
                >
                    <h2
                        id="receipt-notes"
                        className="text-[15px] font-semibold"
                    >
                        What receipt does, by line type
                    </h2>
                    <ul className="grid gap-1 text-sm">
                        {receiptNotes
                            .filter(([type]) => hasStock || type !== 'Stock')
                            .map(([type, text]) => (
                                <li key={type}>
                                    <span className="font-medium">{type}</span>:{' '}
                                    {text}
                                </li>
                            ))}
                    </ul>
                </section>
                <section
                    aria-labelledby="po-totals"
                    className="grid content-start gap-2 rounded-lg border border-border p-4"
                >
                    <h2 id="po-totals" className="text-[15px] font-semibold">
                        Totals
                    </h2>
                    <dl className="grid gap-1.5 text-sm">
                        <Total label="Vatable sales" symbol={symbol}>
                            {order.totals.vatable}
                        </Total>
                        <Total label="Zero-rated / exempt" symbol={symbol}>
                            {order.totals.zero_rated_exempt}
                        </Total>
                        <Total label="VAT 12%" symbol={symbol}>
                            {order.totals.vat}
                        </Total>
                        <Total label="Total" symbol={symbol} strong>
                            {order.totals.total}
                        </Total>
                        {order.totals.ewt_enabled && (
                            <Total
                                label={
                                    'EWT to withhold' +
                                    (order.totals.ewt_note
                                        ? ' (' + order.totals.ewt_note + ')'
                                        : '')
                                }
                                minus
                                symbol={symbol}
                            >
                                {order.totals.ewt}
                            </Total>
                        )}
                        <Total label="Net payable" symbol={symbol} strong>
                            {order.totals.net_payable}
                        </Total>
                        {order.totals.total_php !== null && (
                            <Total label={'Total in pesos @ ' + order.fx_rate}>
                                {order.totals.total_php}
                            </Total>
                        )}
                    </dl>
                    <p className="text-xs text-muted-foreground">
                        {order.totals.prices_include_vat
                            ? 'Prices include VAT.'
                            : 'Prices exclude VAT.'}{' '}
                        {order.totals.ewt_enabled &&
                            'EWT is withheld when paying; Accounts payable issues BIR Form 2307.'}
                    </p>
                </section>
            </div>

            {approval.length > 0 && (
                <section
                    aria-labelledby="po-approval"
                    className="grid gap-2 rounded-lg border border-border p-4"
                >
                    <h2 id="po-approval" className="text-[15px] font-semibold">
                        Approval
                    </h2>
                    <ol className="grid gap-2 text-sm">
                        {approval.map((step) => (
                            <li
                                key={step.step}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <span className="text-muted-foreground tabular-nums">
                                    Step {step.step}
                                </span>
                                <span>{step.role_name ?? 'Any approver'}</span>
                                <StatusBadge
                                    tone={
                                        step.status === 'approved'
                                            ? 'success'
                                            : step.status === 'rejected'
                                              ? 'danger'
                                              : step.status === 'waiting'
                                                ? 'warning'
                                                : 'muted'
                                    }
                                >
                                    {step.status_label}
                                </StatusBadge>
                                {step.approver_name && (
                                    <span className="text-muted-foreground">
                                        {step.approver_name}
                                        {step.acted_at
                                            ? ' · ' + formatDate(step.acted_at)
                                            : ''}
                                    </span>
                                )}
                                {step.comment && (
                                    <span className="text-muted-foreground">
                                        “{step.comment}”
                                    </span>
                                )}
                            </li>
                        ))}
                    </ol>
                </section>
            )}

            <section
                aria-labelledby="po-revisions"
                className="grid gap-2 rounded-lg border border-border p-4"
            >
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <h2 id="po-revisions" className="text-[15px] font-semibold">
                        Revisions
                    </h2>
                    {can.amend && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={edit(order.id).url}>
                                Amend (Rev {nextRevision})
                            </Link>
                        </Button>
                    )}
                </div>
                {revisions.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Revision 1 is recorded when the order is first approved.
                    </p>
                ) : (
                    <ul className="grid gap-1.5 text-sm">
                        {revisions.map((row) => (
                            <li
                                key={row.revision}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <span className="font-medium">
                                    Rev {row.revision}
                                </span>
                                <span className="text-muted-foreground">
                                    {formatDate(row.date)}
                                </span>
                                <span>· {row.summary}</span>
                                {row.change_note && (
                                    <span className="text-muted-foreground">
                                        “{row.change_note}”
                                    </span>
                                )}
                                {row.total !== null && (
                                    <span className="text-muted-foreground">
                                        · ₱{row.total}
                                    </span>
                                )}
                                {row.status === 'approved' &&
                                    row.approved_by && (
                                        <span className="text-muted-foreground">
                                            · approved by {row.approved_by}
                                        </span>
                                    )}
                                {row.status !== 'approved' && (
                                    <StatusBadge
                                        tone={
                                            row.status === 'rejected'
                                                ? 'danger'
                                                : 'warning'
                                        }
                                    >
                                        {row.status_label}
                                    </StatusBadge>
                                )}
                                {row.rejection_comment && (
                                    <span className="text-muted-foreground">
                                        {row.rejected_by
                                            ? row.rejected_by + ': '
                                            : ''}
                                        “{row.rejection_comment}”
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            {order.notes && (
                <InfoCard title="Notes">
                    <p className="text-sm whitespace-pre-line">{order.notes}</p>
                </InfoCard>
            )}

            {activity.length > 0 && (
                <section
                    aria-labelledby="po-activity"
                    className="grid gap-2 rounded-lg border border-border p-4"
                >
                    <h2 id="po-activity" className="text-[15px] font-semibold">
                        Activity
                    </h2>
                    <ul className="grid gap-1 text-sm">
                        {activity.map((entry, position) => (
                            <li key={position} className="flex flex-wrap gap-2">
                                <span className="text-muted-foreground tabular-nums">
                                    {formatDate(entry.at)}
                                </span>
                                <span>{entry.description}</span>
                                <span className="text-muted-foreground">
                                    · {entry.user}
                                </span>
                            </li>
                        ))}
                    </ul>
                </section>
            )}
        </AppLayout>
    );
}

function CancelButton({ orderId }: { orderId: number }) {
    const [open, setOpen] = useState(false);
    const form = useForm({ reason: '' });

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
                    Void
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>
                        Cancel this purchase order?
                    </AlertDialogTitle>
                    <AlertDialogDescription>
                        The order stays on record as cancelled. Orders with any
                        receipt cannot be cancelled.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div className="grid gap-1.5">
                    <Label htmlFor="cancel-reason">Reason</Label>
                    <textarea
                        id="cancel-reason"
                        value={form.data.reason}
                        onChange={(event) =>
                            form.setData('reason', event.target.value)
                        }
                        maxLength={500}
                        rows={3}
                        aria-invalid={form.errors.reason ? true : undefined}
                        aria-describedby="cancel-reason-error"
                        className="rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 aria-invalid:border-destructive dark:bg-muted/50"
                    />
                    <FieldError
                        id="cancel-reason-error"
                        message={form.errors.reason}
                    />
                </div>
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={form.processing}>
                        Keep the order
                    </AlertDialogCancel>
                    <Button
                        variant="destructive"
                        disabled={form.processing}
                        onClick={() =>
                            form.submit(cancel(orderId), {
                                preserveScroll: true,
                                onSuccess: () => setOpen(false),
                            })
                        }
                    >
                        Cancel order
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

function Notice({
    tone,
    title,
    children,
}: {
    tone: 'danger' | 'warning';
    title: string;
    children: ReactNode;
}) {
    return (
        <section
            role="status"
            className={cn(
                'grid gap-1 rounded-lg border px-4 py-3 text-sm',
                tone === 'danger'
                    ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-200'
                    : 'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-500/30 dark:bg-amber-500/10 dark:text-amber-200',
            )}
        >
            <h2 className="font-semibold">{title}</h2>
            <p>{children}</p>
        </section>
    );
}

function ChainItem({
    label,
    value,
    current,
}: {
    label: string;
    value: string;
    current?: boolean;
}) {
    return (
        <div
            className={cn(
                'grid rounded-md border px-3 py-1.5',
                current ? 'border-primary' : 'border-border',
            )}
        >
            <span className="font-medium tabular-nums">{label}</span>
            <span className="text-xs text-muted-foreground">{value}</span>
        </div>
    );
}

function InfoCard({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="grid content-start gap-3 rounded-lg border border-border p-4">
            <h2 className="text-[15px] font-semibold">{title}</h2>
            <div className="grid gap-2 text-sm">{children}</div>
        </section>
    );
}

function PlaceholderCard({ title, text }: { title: string; text: string }) {
    return (
        <section className="grid content-start gap-2 rounded-lg border border-dashed border-border p-4">
            <h2 className="text-[15px] font-semibold">{title}</h2>
            <p className="text-sm text-muted-foreground">{text}</p>
        </section>
    );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
    return (
        <dl className="grid gap-0.5 sm:grid-cols-[7rem_1fr] sm:gap-3">
            <dt className="text-muted-foreground">{label}</dt>
            <dd>{children}</dd>
        </dl>
    );
}

function Total({
    label,
    strong,
    minus,
    symbol = '₱',
    children,
}: {
    label: string;
    strong?: boolean;
    minus?: boolean;
    symbol?: string;
    /** Null when the user may not see prices: shown as a dash. */
    children: string | null;
}) {
    return (
        <div
            className={cn(
                'flex justify-between gap-3',
                strong && 'border-t border-border pt-1.5 font-semibold',
            )}
        >
            <dt className={strong ? '' : 'text-muted-foreground'}>{label}</dt>
            <dd className="whitespace-nowrap tabular-nums">
                {children === null
                    ? '—'
                    : (minus ? '−' : '') + symbol + children}
            </dd>
        </div>
    );
}
