import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { FieldError, numCell, PageHeader } from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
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
import { money } from '@/lib/inventory-format';
import { useCan } from '@/lib/permissions';
import { recostStatusTones } from '@/lib/recost';
import {
    discard,
    index,
    post as postRecost,
    refresh,
} from '@/routes/accounting/recost';
import { show as showDocument } from '@/routes/inventory/documents';
import type { Display } from '@/types/inventory';

type Job = {
    id: number;
    number: string;
    status: string;
    status_label: string;
    open: boolean;
    trigger: string;
    trigger_document: string | null;
    from_date: string;
    maker: string;
    posted_by: string | null;
    posted_at: string | null;
    can_post: boolean;
    created: string | null;
    previewed_at: string | null;
    move_watermark: number | null;
    value_difference: Display;
    failure_message: string | null;
    cancel_reason: string | null;
    cancelled_by: string | null;
    cancelled_at: string | null;
};

type ItemRow = {
    id: number;
    sku: string;
    name: string;
    uom: string;
    qty_on_hand: string | null;
    old_average: Display;
    new_average: Display;
    old_value: Display;
    new_value: Display;
    difference: Display;
    moves_replayed: number;
    affected: number;
    skip_reason: string | null;
    nothing_to_recost: boolean;
    open: boolean;
};

type LineRow = {
    id: number;
    sku: string;
    date: string;
    document: string | null;
    document_id: number | null;
    what: string;
    order_status: string | null;
    order_closed: boolean;
    qty: string | null;
    old_unit_cost: Display;
    new_unit_cost: Display;
    difference: Display;
    corrected_to: string;
    entry_date: string;
    frozen: boolean;
    residual: boolean;
};

type GlRow = {
    account: string;
    name: string;
    debit: Display;
    credit: Display;
    dates: string;
};

export default function RecostJobShow({
    job,
    frozenUntil,
    catchUpDate,
    items,
    lines,
    gl,
}: {
    job: Job;
    frozenUntil: string | null;
    catchUpDate: string | null;
    items: ItemRow[];
    lines: LineRow[];
    gl: { rows: GlRow[]; debit: Display; credit: Display };
}) {
    const can = useCan();
    const canRun = can('inventory.recost.run') && job.open;
    const { errors } = usePage().props as {
        errors?: Record<string, string | undefined>;
    };
    const [reason, setReason] = useState('');
    const [discarding, setDiscarding] = useState(false);
    const [busy, setBusy] = useState(false);
    const frozenLines = lines.filter((line) => line.frozen);
    const isPreview = job.status === 'preview';

    function post(url: ReturnType<typeof refresh>, data = {}) {
        setBusy(true);
        router.post(url, data, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    }

    return (
        <AppLayout
            title={job.number}
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'Recost jobs', href: index().url },
                { label: job.number },
            ]}
        >
            <PageHeader
                title={job.number}
                subtitle={
                    <>
                        From {job.from_date} · {job.trigger}
                        {job.trigger_document
                            ? ' ' + job.trigger_document
                            : ''}{' '}
                        · {job.maker} · created {job.created ?? '—'}
                        {job.previewed_at && ' · preview ' + job.previewed_at}
                    </>
                }
                actions={
                    <StatusBadge
                        tone={recostStatusTones[job.status] ?? 'muted'}
                    >
                        {job.status_label}
                    </StatusBadge>
                }
            />

            {(job.status === 'posted' ||
                job.status === 'preview' ||
                job.status === 'queued') && (
                <p
                    role="status"
                    className="rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300"
                >
                    {job.status === 'posted'
                        ? `Posted by ${job.posted_by ?? 'another reviewer'} on ${job.posted_at ?? '—'}. Valuation is updated; journal entries are pending GL posting.`
                        : job.status === 'queued'
                          ? 'Queued. The nightly worker will build the preview for independent review.'
                          : 'Preview only. A different authorized reviewer must post this job.'}
                </p>
            )}

            {job.failure_message && (
                <p
                    role="alert"
                    className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                >
                    Failed: {job.failure_message}
                </p>
            )}
            {job.status === 'cancelled' && (
                <p className="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm">
                    Discarded by {job.cancelled_by ?? '—'} on{' '}
                    {job.cancelled_at ?? '—'}: {job.cancel_reason}
                </p>
            )}

            {job.can_post && (
                <section
                    aria-label="Independent review"
                    className="grid gap-3 rounded-md border border-border p-4"
                >
                    <p className="text-sm">
                        Posting updates moving-average valuation and creates
                        pending journal entries. This action cannot be undone.
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        disabled={busy}
                        onClick={() => post(postRecost(job.id))}
                    >
                        {busy ? 'Posting…' : 'Approve and post recost'}
                    </Button>
                </section>
            )}

            <section aria-labelledby="items-heading" className="grid gap-3">
                <h2 id="items-heading" className="text-[15px] font-semibold">
                    Average cost and stock value
                </h2>
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty now
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Average as posted
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Recomputed
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Value as posted (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Recomputed (₱)
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Difference (₱)
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {items.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell>
                                        <span className="font-mono text-xs">
                                            {item.sku}
                                        </span>{' '}
                                        {item.name}
                                        {item.skip_reason ? (
                                            <span className="block text-xs text-muted-foreground">
                                                {item.nothing_to_recost
                                                    ? 'Nothing to recost: no issues or sales are dated after ' +
                                                      job.from_date +
                                                      ' for ' +
                                                      item.sku +
                                                      '.'
                                                    : item.skip_reason}
                                            </span>
                                        ) : (
                                            isPreview && (
                                                <span className="block text-xs text-muted-foreground">
                                                    {item.moves_replayed} moves
                                                    replayed ·{' '}
                                                    {item.affected === 0
                                                        ? 'replay matches the posted costs'
                                                        : item.affected +
                                                          ' affected'}
                                                </span>
                                            )
                                        )}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {item.qty_on_hand === null
                                            ? '—'
                                            : item.qty_on_hand + ' ' + item.uom}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(item.old_average)}
                                    </TableCell>
                                    <TableCell
                                        className={numCell + ' font-semibold'}
                                    >
                                        {money(item.new_average)}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(item.old_value)}
                                    </TableCell>
                                    <TableCell
                                        className={numCell + ' font-semibold'}
                                    >
                                        {money(item.new_value)}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(item.difference)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                {isPreview && job.value_difference !== null && (
                    <p className="text-sm text-muted-foreground">
                        Total stock value difference: ₱{job.value_difference}.
                        Move watermark: #{job.move_watermark ?? '—'} (last stock
                        move of these items when the preview was built).
                    </p>
                )}
            </section>

            {frozenUntil && (
                <section
                    aria-labelledby="frozen-heading"
                    className="grid gap-1 rounded-md border border-border p-4 text-sm"
                >
                    <h2
                        id="frozen-heading"
                        className="text-[15px] font-semibold"
                    >
                        Frozen period
                    </h2>
                    <p>
                        Stock frozen up to {frozenUntil}.{' '}
                        {frozenLines.length === 0
                            ? 'No affected move falls in frozen days.'
                            : frozenLines.length +
                              ' affected move(s) in frozen days are dated ' +
                              catchUpDate +
                              ' as a catch-up (“Catch-up for frozen period up to ' +
                              frozenUntil +
                              ', ' +
                              job.number +
                              '”).'}
                    </p>
                </section>
            )}

            <section aria-labelledby="moves-heading" className="grid gap-3">
                <div className="grid gap-1">
                    <h2
                        id="moves-heading"
                        className="text-[15px] font-semibold"
                    >
                        Affected moves
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Outbound moves dated after {job.from_date}. Posted moves
                        are never edited; each row becomes a correcting entry
                        linked to the move.
                    </p>
                </div>
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Date</TableHead>
                                <TableHead scope="col">Document</TableHead>
                                <TableHead scope="col">What</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Old unit cost
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    New unit cost
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Difference (₱)
                                </TableHead>
                                <TableHead scope="col">Corrected to</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>
                                        {line.date}
                                        {line.frozen && (
                                            <span className="block text-xs text-amber-700 dark:text-amber-300">
                                                Frozen: catch-up on{' '}
                                                {line.entry_date}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {line.document_id !== null &&
                                        line.document ? (
                                            <Link
                                                href={
                                                    showDocument(
                                                        line.document_id,
                                                    ).url
                                                }
                                                className="font-mono text-xs hover:underline"
                                            >
                                                {line.document}
                                            </Link>
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <span className="font-mono text-xs">
                                            {line.sku}
                                        </span>{' '}
                                        {line.what}
                                        {line.order_status && (
                                            <StatusBadge
                                                tone={
                                                    line.order_closed
                                                        ? 'muted'
                                                        : 'info'
                                                }
                                                className="ml-1.5"
                                            >
                                                {line.order_status}
                                            </StatusBadge>
                                        )}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.qty ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.residual
                                            ? '—'
                                            : money(line.old_unit_cost)}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.residual
                                            ? '—'
                                            : money(line.new_unit_cost)}
                                    </TableCell>
                                    <TableCell
                                        className={numCell + ' font-semibold'}
                                    >
                                        {money(line.difference)}
                                    </TableCell>
                                    <TableCell>{line.corrected_to}</TableCell>
                                </TableRow>
                            ))}
                            {lines.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={8}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {isPreview
                                            ? 'Nothing to recost: the replay matches the posted costs.'
                                            : 'No preview lines.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
            </section>

            {gl.rows.length > 0 && (
                <section aria-labelledby="gl-heading" className="grid gap-3">
                    <div className="grid gap-1">
                        <h2
                            id="gl-heading"
                            className="text-[15px] font-semibold"
                        >
                            GL impact by account
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            What posting would write (a later release). A cost
                            decrease puts stock up and COGS, WIP, variance or
                            loss down; an increase swaps the sides.
                        </p>
                    </div>
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Account</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Debit (₱)
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Credit (₱)
                                    </TableHead>
                                    <TableHead scope="col">
                                        Entry date
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {gl.rows.map((row) => (
                                    <TableRow key={row.account}>
                                        <TableCell>
                                            <span className="font-mono text-xs">
                                                {row.account}
                                            </span>{' '}
                                            {row.name}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.debit ?? ''}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.credit ?? ''}
                                        </TableCell>
                                        <TableCell className="text-xs">
                                            {row.dates}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                <TableRow>
                                    <TableCell className="font-semibold">
                                        Total
                                    </TableCell>
                                    <TableCell
                                        className={numCell + ' font-semibold'}
                                    >
                                        {money(gl.debit)}
                                    </TableCell>
                                    <TableCell
                                        className={numCell + ' font-semibold'}
                                    >
                                        {money(gl.credit)}
                                    </TableCell>
                                    <TableCell />
                                </TableRow>
                            </TableBody>
                        </Table>
                    </div>
                </section>
            )}

            {canRun && (
                <section
                    aria-label="Actions"
                    className="grid gap-3 rounded-md border border-border p-4"
                >
                    <FieldError message={errors?.job} />
                    {discarding ? (
                        <div className="grid gap-2">
                            <Label htmlFor="reason">
                                Reason for discarding (required)
                            </Label>
                            <textarea
                                id="reason"
                                className="min-h-20 rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                                value={reason}
                                aria-invalid={!!errors?.reason}
                                onChange={(event) =>
                                    setReason(event.target.value)
                                }
                            />
                            <FieldError message={errors?.reason} />
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="destructive"
                                    disabled={busy}
                                    onClick={() =>
                                        post(discard(job.id), { reason })
                                    }
                                >
                                    Discard job
                                </Button>
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setDiscarding(false)}
                                >
                                    Keep the job
                                </Button>
                            </div>
                        </div>
                    ) : (
                        <div className="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => setDiscarding(true)}
                            >
                                Discard
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                disabled={busy}
                                onClick={() => post(refresh(job.id))}
                            >
                                {busy ? 'Refreshing…' : 'Refresh preview'}
                            </Button>
                        </div>
                    )}
                    <p className="text-xs text-muted-foreground">
                        Refresh rebuilds the lines from the current moves.
                        Discard keeps the job in the log and frees its items for
                        a new job.
                    </p>
                </section>
            )}
        </AppLayout>
    );
}
