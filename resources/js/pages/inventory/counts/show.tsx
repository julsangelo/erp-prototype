import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    ConfirmButton,
    FieldError,
    Kpi,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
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
import {
    countStatusLabels,
    countStatusTones,
    money,
} from '@/lib/inventory-format';
import {
    approve,
    cancel,
    index,
    reject,
    save,
    start,
    submit,
} from '@/routes/inventory/counts';
import { show as showDocument } from '@/routes/inventory/documents';

type CountLine = {
    id: number;
    item: string;
    sku: string;
    location: string;
    lot: string | null;
    uom: string;
    expected: string;
    counted_qty: string | null;
    variance: string | null;
    has_variance: boolean;
    value: string | null;
    reason_code_id: number | null;
    moves_since: string | null;
};

type Props = {
    count: {
        id: number;
        number: string;
        name: string;
        type_label: string;
        status: string;
        scope: string;
        snapshot_at: string | null;
        counters: string | null;
        created_by: string;
        adjustment_document: { id: number; number: string } | null;
    };
    stats: {
        lines_total: number;
        lines_counted: number;
        lines_with_variance: number;
        net_variance_value: string | null;
    };
    lines: CountLine[];
    reasonCodes: { id: number; code: string; name: string }[];
    can: Record<
        'start' | 'save' | 'submit' | 'approve' | 'reject' | 'cancel',
        boolean
    >;
    sodNotice: string | null;
    idempotencyKey: string;
};

const NONE = 'none';

export default function CountShow({
    count,
    stats,
    lines,
    reasonCodes,
    can,
    sodNotice,
    idempotencyKey,
}: Props) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [entries, setEntries] = useState(() =>
        Object.fromEntries(
            lines.map((line) => [
                line.id,
                {
                    counted_qty: line.counted_qty ?? '',
                    reason_code_id: line.reason_code_id
                        ? String(line.reason_code_id)
                        : NONE,
                },
            ]),
        ),
    );
    const [onlyVariance, setOnlyVariance] = useState(false);
    const [uncountedAsZero, setUncountedAsZero] = useState(false);
    const [comment, setComment] = useState('');
    const editable = can.save;
    const visible = onlyVariance
        ? lines.filter((line) => line.has_variance)
        : lines;

    function payload() {
        return lines.map((line) => ({
            id: line.id,
            counted_qty: entries[line.id]?.counted_qty || null,
            reason_code_id:
                entries[line.id]?.reason_code_id &&
                entries[line.id]?.reason_code_id !== NONE
                    ? Number(entries[line.id]?.reason_code_id)
                    : null,
        }));
    }

    function lineError(position: number, field: string) {
        return errors['lines.' + position + '.' + field];
    }

    return (
        <AppLayout
            title={count.number}
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Stock counts', href: index().url },
                { label: count.number },
            ]}
        >
            <PageHeader
                title={count.name}
                subtitle={
                    <>
                        {count.number} · {count.type_label} · {count.scope}
                        {count.snapshot_at &&
                            ' · snapshot taken ' + count.snapshot_at}
                        {count.counters && ' · counters: ' + count.counters}
                    </>
                }
                actions={
                    <>
                        <StatusBadge
                            tone={countStatusTones[count.status] ?? 'muted'}
                        >
                            {countStatusLabels[count.status] ?? count.status}
                        </StatusBadge>
                        {can.start && (
                            <Button
                                size="sm"
                                onClick={() => router.post(start(count.id))}
                            >
                                Start count
                            </Button>
                        )}
                        {can.save && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.post(
                                        save(count.id),
                                        { lines: payload() },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Save counts
                            </Button>
                        )}
                        {can.submit && (
                            <Button
                                size="sm"
                                onClick={() =>
                                    router.post(
                                        submit(count.id),
                                        {
                                            lines: payload(),
                                            uncounted_as_zero: uncountedAsZero,
                                        },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Submit variances for approval
                            </Button>
                        )}
                        {can.cancel && (
                            <ConfirmButton
                                label="Cancel count"
                                variant="outline"
                                title="Cancel this count?"
                                description="Nothing is posted. The count stays in the list as cancelled."
                                onConfirm={() => router.post(cancel(count.id))}
                            />
                        )}
                    </>
                }
            />
            {errors.document && <FieldError message={errors.document} />}
            {count.adjustment_document && (
                <p className="text-sm">
                    Posted as{' '}
                    <Link
                        className="font-mono underline"
                        href={showDocument(count.adjustment_document.id).url}
                    >
                        {count.adjustment_document.number}
                    </Link>
                    .
                </p>
            )}
            <div className="grid gap-3 sm:grid-cols-3">
                <Kpi
                    label="Lines counted"
                    value={stats.lines_counted + ' of ' + stats.lines_total}
                />
                <Kpi
                    label="Lines with variance"
                    value={stats.lines_with_variance}
                    note="Each needs a reason code"
                />
                <Kpi
                    label="Net variance value"
                    value={money(stats.net_variance_value)}
                    note="Posted as one adjustment after approval"
                />
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={onlyVariance}
                        onChange={(event) =>
                            setOnlyVariance(event.target.checked)
                        }
                    />
                    Show only lines with variance
                </label>
                <p className="text-xs text-muted-foreground">
                    Expected quantities are frozen at the snapshot. Moves posted
                    during the count are shown separately, never recalculated.
                </p>
            </div>
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Item</TableHead>
                            <TableHead scope="col">Bin</TableHead>
                            <TableHead scope="col">Lot</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Expected
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Moves since snapshot
                            </TableHead>
                            <TableHead scope="col">Counted</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Variance
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Value
                            </TableHead>
                            <TableHead scope="col">Reason</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {visible.map((line) => {
                            const position = lines.indexOf(line);
                            const entry = entries[line.id];
                            const negative = line.variance?.startsWith('-');

                            return (
                                <TableRow
                                    key={line.id}
                                    className={
                                        line.has_variance
                                            ? negative
                                                ? 'bg-red-50/40 dark:bg-red-500/5'
                                                : 'bg-green-50/40 dark:bg-green-500/5'
                                            : undefined
                                    }
                                >
                                    <TableCell>
                                        {line.item}
                                        <span className="ml-2 font-mono text-xs text-muted-foreground">
                                            {line.sku}
                                        </span>
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {line.location}
                                    </TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {line.lot ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {line.expected} {line.uom}
                                    </TableCell>
                                    <TableCell
                                        className={
                                            numCell + ' text-muted-foreground'
                                        }
                                    >
                                        {line.moves_since ?? '—'}
                                    </TableCell>
                                    <TableCell className="w-36">
                                        {editable ? (
                                            <>
                                                <Label
                                                    htmlFor={
                                                        'counted-' + line.id
                                                    }
                                                    className="sr-only"
                                                >
                                                    Counted {line.item}
                                                </Label>
                                                <Input
                                                    id={'counted-' + line.id}
                                                    inputMode="decimal"
                                                    className="h-8 text-right"
                                                    value={
                                                        entry?.counted_qty ?? ''
                                                    }
                                                    aria-invalid={
                                                        !!lineError(
                                                            position,
                                                            'counted_qty',
                                                        )
                                                    }
                                                    onChange={(event) =>
                                                        setEntries((state) => ({
                                                            ...state,
                                                            [line.id]: {
                                                                counted_qty:
                                                                    event.target
                                                                        .value,
                                                                reason_code_id:
                                                                    state[
                                                                        line.id
                                                                    ]
                                                                        ?.reason_code_id ??
                                                                    NONE,
                                                            },
                                                        }))
                                                    }
                                                />
                                                <FieldError
                                                    message={lineError(
                                                        position,
                                                        'counted_qty',
                                                    )}
                                                />
                                            </>
                                        ) : (
                                            (line.counted_qty ?? 'Not counted')
                                        )}
                                    </TableCell>
                                    <TableCell
                                        className={
                                            numCell +
                                            (line.has_variance
                                                ? negative
                                                    ? ' text-red-700 dark:text-red-400'
                                                    : ' text-green-700 dark:text-green-400'
                                                : '')
                                        }
                                    >
                                        {line.variance ?? 'Not counted'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(line.value)}
                                    </TableCell>
                                    <TableCell className="w-48">
                                        {editable ? (
                                            <>
                                                <SelectBox
                                                    size="sm"
                                                    label={
                                                        'Reason for ' +
                                                        line.item
                                                    }
                                                    value={
                                                        entry?.reason_code_id ??
                                                        NONE
                                                    }
                                                    invalid={
                                                        !!lineError(
                                                            position,
                                                            'reason_code_id',
                                                        )
                                                    }
                                                    onChange={(value) =>
                                                        setEntries((state) => ({
                                                            ...state,
                                                            [line.id]: {
                                                                counted_qty:
                                                                    state[
                                                                        line.id
                                                                    ]
                                                                        ?.counted_qty ??
                                                                    '',
                                                                reason_code_id:
                                                                    value,
                                                            },
                                                        }))
                                                    }
                                                    options={[
                                                        {
                                                            value: NONE,
                                                            label: 'No reason',
                                                        },
                                                        ...reasonCodes.map(
                                                            (reason) => ({
                                                                value: String(
                                                                    reason.id,
                                                                ),
                                                                label:
                                                                    reason.code +
                                                                    ' · ' +
                                                                    reason.name,
                                                            }),
                                                        ),
                                                    ]}
                                                />
                                                <FieldError
                                                    message={lineError(
                                                        position,
                                                        'reason_code_id',
                                                    )}
                                                />
                                            </>
                                        ) : (
                                            (reasonCodes.find(
                                                (reason) =>
                                                    reason.id ===
                                                    line.reason_code_id,
                                            )?.name ?? '—')
                                        )}
                                    </TableCell>
                                </TableRow>
                            );
                        })}
                        {visible.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={9}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    {count.status === 'draft'
                                        ? 'Start the count to take the snapshot of expected quantities.'
                                        : 'No lines to show.'}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            {can.submit && (
                <label className="flex items-center gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={uncountedAsZero}
                        onChange={(event) =>
                            setUncountedAsZero(event.target.checked)
                        }
                    />
                    Treat uncounted lines as zero when submitting
                </label>
            )}
            {sodNotice && (
                <p className="text-sm text-muted-foreground">{sodNotice}</p>
            )}
            {(can.approve || can.reject) && (
                <div className="grid max-w-xl gap-3 rounded-md border border-border p-4">
                    <Label htmlFor="comment">Comment (for rejection)</Label>
                    <Input
                        id="comment"
                        value={comment}
                        onChange={(event) => setComment(event.target.value)}
                    />
                    <div className="flex gap-2">
                        {can.reject && (
                            <Button
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    router.post(reject(count.id), { comment })
                                }
                            >
                                Send back to counting
                            </Button>
                        )}
                        {can.approve && (
                            <Button
                                size="sm"
                                onClick={() =>
                                    router.post(approve(count.id), {
                                        idempotency_key: idempotencyKey,
                                    })
                                }
                            >
                                Approve and post
                            </Button>
                        )}
                    </div>
                </div>
            )}
        </AppLayout>
    );
}
