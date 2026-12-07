import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    FieldError,
    numCell,
    PageHeader,
    TabBar,
} from '@/components/inventory/shared';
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
import {
    documentStatusLabels,
    documentStatusTones,
    money,
} from '@/lib/inventory-format';
import { approve, index, reject } from '@/routes/inventory/approvals';
import { show as showCount } from '@/routes/inventory/counts';
import { show as showDocument } from '@/routes/inventory/documents';

type Tab = 'waiting' | 'mine' | 'history';

type Row = {
    kind: 'document' | 'count';
    id: number | null;
    number: string;
    type_label: string;
    summary: string;
    created_by: string;
    value: string | null;
    waiting: string;
};

type Detail = {
    id: number;
    number: string;
    type_label: string;
    status: string;
    created_by: string;
    created_at: string | null;
    reason: string | null;
    route: string;
    notes: string | null;
    value: string | null;
    lines: {
        item: string;
        lot: string | null;
        location: string;
        qty: string;
        value: string | null;
    }[];
    can_approve: boolean;
    is_own: boolean;
};

export default function ApprovalsIndex({
    tab,
    counts,
    rows,
    selected,
    ownWaiting,
    idempotencyKey,
}: {
    tab: Tab;
    counts: { waiting: number; mine: number };
    rows: Row[];
    selected: Detail | null;
    ownWaiting: string[];
    idempotencyKey: string;
}) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [comment, setComment] = useState('');

    function open(row: Row) {
        if (row.id === null) {
            return;
        }

        if (row.kind === 'count') {
            router.get(showCount(row.id).url);

            return;
        }

        router.get(
            index({ query: { tab, document: row.id } }).url,
            {},
            { preserveScroll: true },
        );
    }

    return (
        <AppLayout
            title="Approvals"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Approvals' }]}
        >
            <PageHeader
                title="Approvals"
                subtitle="Adjustments, scrap, count variances and opening balances waiting for your decision."
            />
            <TabBar<Tab>
                label="Approvals"
                value={tab}
                tabs={[
                    {
                        key: 'waiting',
                        label: 'Waiting for me',
                        count: counts.waiting,
                    },
                    {
                        key: 'mine',
                        label: 'Submitted by me',
                        count: counts.mine,
                    },
                    { key: 'history', label: 'History' },
                ]}
                onChange={(key) =>
                    router.get(index({ query: { tab: key } }).url)
                }
            />
            <div className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_26rem]">
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Document</TableHead>
                                <TableHead scope="col">Summary</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Value
                                </TableHead>
                                <TableHead scope="col">
                                    {tab === 'history' ? 'When' : 'Waiting'}
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.map((row, position) => (
                                <TableRow
                                    key={position}
                                    className={
                                        'cursor-pointer ' +
                                        (row.kind === 'document' &&
                                        row.id === selected?.id
                                            ? 'bg-muted/50'
                                            : '')
                                    }
                                    onClick={() => open(row)}
                                >
                                    <TableCell>
                                        <span className="font-mono text-xs">
                                            {row.number}
                                        </span>
                                        <span className="block text-xs text-muted-foreground">
                                            {row.type_label}
                                        </span>
                                    </TableCell>
                                    <TableCell>
                                        {row.summary}
                                        <span className="block text-xs text-muted-foreground">
                                            {row.created_by}
                                        </span>
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(row.value)}
                                    </TableCell>
                                    <TableCell>{row.waiting}</TableCell>
                                </TableRow>
                            ))}
                            {rows.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        Nothing here.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
                {selected && (
                    <section
                        aria-label="Document detail"
                        className="grid content-start gap-3 rounded-md border border-border p-4 text-sm"
                    >
                        <div className="flex items-center justify-between gap-2">
                            <Link
                                href={showDocument(selected.id).url}
                                className="font-mono font-semibold hover:underline"
                            >
                                {selected.number}
                            </Link>
                            <StatusBadge
                                tone={
                                    documentStatusTones[selected.status] ??
                                    'muted'
                                }
                            >
                                {documentStatusLabels[selected.status] ??
                                    selected.status}
                            </StatusBadge>
                        </div>
                        <dl className="grid grid-cols-[8rem_1fr] gap-1">
                            <dt className="text-muted-foreground">Type</dt>
                            <dd>{selected.type_label}</dd>
                            <dt className="text-muted-foreground">
                                Created by
                            </dt>
                            <dd>
                                {selected.created_by}, {selected.created_at}
                            </dd>
                            <dt className="text-muted-foreground">Reason</dt>
                            <dd>{selected.reason ?? '—'}</dd>
                            <dt className="text-muted-foreground">From → to</dt>
                            <dd>{selected.route}</dd>
                            <dt className="text-muted-foreground">Value</dt>
                            <dd className="tabular-nums">
                                {money(selected.value)}
                            </dd>
                        </dl>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col">Location</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Qty
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Value
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {selected.lines.map((line, position) => (
                                    <TableRow key={position}>
                                        <TableCell>
                                            {line.item}
                                            {line.lot && (
                                                <span className="block font-mono text-xs text-muted-foreground">
                                                    {line.lot}
                                                </span>
                                            )}
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {line.location}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {line.qty}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {money(line.value)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        {selected.can_approve && (
                            <div className="grid gap-2">
                                <Label htmlFor="comment">
                                    Comment (required to reject)
                                </Label>
                                <textarea
                                    id="comment"
                                    className="min-h-20 rounded-md border border-input bg-transparent px-3 py-2 text-sm"
                                    value={comment}
                                    aria-invalid={!!errors.comment}
                                    onChange={(event) =>
                                        setComment(event.target.value)
                                    }
                                />
                                <FieldError message={errors.comment} />
                                <FieldError message={errors.document} />
                                <div className="flex justify-end gap-2">
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            router.post(
                                                reject(selected.id),
                                                { comment },
                                                { preserveScroll: true },
                                            )
                                        }
                                    >
                                        Reject
                                    </Button>
                                    <Button
                                        size="sm"
                                        onClick={() =>
                                            router.post(approve(selected.id), {
                                                idempotency_key: idempotencyKey,
                                            })
                                        }
                                    >
                                        Approve and post
                                    </Button>
                                </div>
                            </div>
                        )}
                        {selected.is_own && (
                            <p className="text-xs text-muted-foreground">
                                You cannot approve what you created.
                            </p>
                        )}
                    </section>
                )}
            </div>
            {ownWaiting.length > 0 && (
                <p className="text-sm text-muted-foreground">
                    You cannot approve what you created. {ownWaiting.join(', ')}{' '}
                    (yours) {ownWaiting.length === 1 ? 'waits' : 'wait'} for
                    another approver.
                </p>
            )}
        </AppLayout>
    );
}
