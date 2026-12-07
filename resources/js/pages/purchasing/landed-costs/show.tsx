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
import { landedCostTones } from '@/lib/landed-costs';
import { show as orderShow } from '@/routes/purchasing/orders';
import { cancel, edit, index, post } from '@/routes/purchasing/landed-costs';
import type { LandedCostShowProps } from '@/types/landed-costs';
import { formatDate } from '../format';

export default function LandedCostShow({
    landedCost,
    lines,
    charges,
    totals,
    previewVisible,
    warnings,
    can,
    sod_blocked: sodBlocked,
    accounts,
}: LandedCostShowProps) {
    const [busy, setBusy] = useState(false);
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const draft = landedCost.status === 'draft';
    const orders = new Map(
        lines.flatMap((line) =>
            line.order ? [[line.order.id, line.order] as const] : [],
        ),
    );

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
            title={landedCost.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Import shipments', href: index().url },
                { label: landedCost.number },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight tabular-nums">
                            {landedCost.number}
                        </h1>
                        <StatusBadge tone={landedCostTones[landedCost.status]}>
                            {landedCost.status_label}
                        </StatusBadge>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        {landedCost.kind_label}
                        {landedCost.reference
                            ? ' · ' + landedCost.reference
                            : ''}
                        {' · split by '}
                        {landedCost.split_label.toLowerCase()}
                    </p>
                </div>
                <div className="flex flex-wrap gap-2">
                    {can.cancel && (
                        <ReasonButton
                            id="cancel-landed-cost"
                            label="Cancel"
                            title={'Cancel ' + landedCost.number + '?'}
                            description="Only drafts can be cancelled. This cannot be undone."
                            route={cancel(landedCost.id)}
                            submitLabel="Cancel document"
                            disabled={busy}
                        />
                    )}
                    {can.edit && (
                        <Button asChild variant="outline" size="sm">
                            <Link href={edit(landedCost.id).url}>Edit</Link>
                        </Button>
                    )}
                    {can.post && (
                        <ConfirmButton
                            label="Post landed cost"
                            title={'Post ' + landedCost.number + '?'}
                            description="Raises the stock value, sends the used share to WIP or COGS and books import VAT. A posted landed cost cannot be reversed."
                            disabled={busy}
                            onConfirm={() => act(post(landedCost.id))}
                        />
                    )}
                </div>
            </div>

            {(errors.document || errors.idempotency_key || errors.date) && (
                <p
                    role="alert"
                    className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                >
                    {errors.document ?? errors.idempotency_key ?? errors.date}
                </p>
            )}

            {warnings.length > 0 && (
                <Notice
                    tone="warning"
                    title="This draft cannot be posted as it is"
                >
                    <ul className="list-disc pl-5">
                        {warnings.map((warning) => (
                            <li key={warning}>{warning}</li>
                        ))}
                    </ul>
                    Cancel this draft and create a new one from the current
                    receipts.
                </Notice>
            )}

            {sodBlocked && (
                <Notice tone="info" title="Someone else posts this">
                    You created this document, so a different accountant has to
                    post it.
                </Notice>
            )}

            {landedCost.status === 'cancelled' && (
                <Notice tone="danger" title="Cancelled">
                    {landedCost.cancel_reason ?? 'No reason given'}
                    {landedCost.cancelled_at
                        ? ' on ' + formatDate(landedCost.cancelled_at)
                        : ''}
                </Notice>
            )}

            <div className="grid gap-4 lg:grid-cols-3">
                <InfoCard title="Document">
                    <InfoRow label="Posting date">
                        {formatDate(landedCost.posting_date)}
                    </InfoRow>
                    <InfoRow label="Orders">
                        {orders.size === 0
                            ? '—'
                            : [...orders.values()].map((order) => (
                                  <Link
                                      key={order.id}
                                      href={orderShow(order.id).url}
                                      className="mr-2 tabular-nums hover:underline"
                                  >
                                      {order.number}
                                  </Link>
                              ))}
                    </InfoRow>
                    {landedCost.posted_at && (
                        <InfoRow label="Posted">
                            {formatDate(landedCost.posted_at)}
                        </InfoRow>
                    )}
                    {landedCost.notes && (
                        <InfoRow label="Notes">{landedCost.notes}</InfoRow>
                    )}
                </InfoCard>
                <InfoCard title="Result">
                    <dl className="grid gap-1.5">
                        <Total label="Goods">{totals.goods}</Total>
                        <Total label="Added to cost">{totals.cost}</Total>
                        <Total label="Landed cost" strong>
                            {totals.landed}
                        </Total>
                        <Total label="Input VAT (not stock)">
                            {totals.input_vat}
                        </Total>
                    </dl>
                </InfoCard>
                <InfoCard title="Posting">
                    <p>
                        Cost charges: Dr inventory (or WIP / COGS for the part
                        already used) / Cr {accounts.credit} Accrued import
                        costs.
                    </p>
                    <p>
                        Import VAT: Dr {accounts.input_vat} Input VAT / Cr{' '}
                        {accounts.credit}. It never goes into stock.
                    </p>
                </InfoCard>
            </div>

            <section aria-labelledby="lc-charges" className="grid gap-2">
                <h2 id="lc-charges" className="text-[15px] font-semibold">
                    Charges
                </h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Charge</TableHead>
                                <TableHead scope="col">Paid to</TableHead>
                                <TableHead scope="col">Currency</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Amount
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Amount (₱)
                                </TableHead>
                                <TableHead scope="col">Treatment</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {charges.map((charge) => (
                                <TableRow key={charge.id}>
                                    <TableCell>
                                        {charge.type_label}
                                        {charge.description
                                            ? ' · ' + charge.description
                                            : ''}
                                    </TableCell>
                                    <TableCell>
                                        {charge.supplier ?? '—'}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {charge.currency === 'PHP'
                                            ? 'PHP'
                                            : charge.currency +
                                              ' @ ' +
                                              charge.fx_rate}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {charge.amount ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {charge.amount_php ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        {charge.treatment_label}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            <section aria-labelledby="lc-allocation" className="grid gap-2">
                <h2 id="lc-allocation" className="text-[15px] font-semibold">
                    {draft ? 'Allocation preview' : 'Allocation'}
                </h2>
                <p className="text-sm text-muted-foreground">
                    Stock already used takes its share to WIP or COGS, so
                    on-hand cost is not overstated.
                    {!previewVisible &&
                        ' Where the cost goes needs the costs permission.'}
                </p>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Receipt line</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Value (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Share
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Allocated (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    To stock (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    To WIP / COGS / other (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Unit cost
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>
                                        <span className="tabular-nums">
                                            {line.receipt}
                                        </span>{' '}
                                        {line.item}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.qty} {line.unit}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.basis_value ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.share_pct}%
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.allocated ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.where?.on_hand ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.where
                                            ? [
                                                  line.where.wip !== '0.00'
                                                      ? line.where.wip + ' WIP'
                                                      : null,
                                                  line.where.cogs !== '0.00'
                                                      ? line.where.cogs +
                                                        ' COGS'
                                                      : null,
                                                  line.where.other !== '0.00'
                                                      ? line.where.other +
                                                        ' other'
                                                      : null,
                                              ]
                                                  .filter(Boolean)
                                                  .join(' · ') || '0.00'
                                            : '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.where
                                            ? line.where.old_unit_cost +
                                              ' → ' +
                                              line.where.new_unit_cost
                                            : '—'}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>
        </AppLayout>
    );
}
