import { Link, router, useForm } from '@inertiajs/react';
import StatusBadge from '@/components/status-badge';
import type { StatusTone } from '@/components/status-badge';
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
import { approve, index, reject } from '@/routes/purchasing/approvals';
import FieldError from '../field-error';
import { formatDate, peso } from '../format';

type Tab = { value: string; label: string; count: number };

type Item = {
    step_id: number;
    document_type: string;
    document_type_label: string;
    label: string;
    url: string;
    /** In pesos; null without purchasing.prices.view. */
    amount: string | null;
    revision: number;
    step: number;
    steps_total: number;
    approver_role: string | null;
    requested_by: string | null;
    department: string | null;
    waiting_since: string | null;
};

type TimelineStep = {
    step: number;
    role_name: string | null;
    approver_name: string | null;
    status: string;
    status_label: string;
    acted_at: string | null;
    comment: string | null;
};

type Selected = Item & { steps: TimelineStep[] };

const stepTones: Record<string, StatusTone> = {
    pending: 'muted',
    waiting: 'warning',
    approved: 'success',
    rejected: 'danger',
    skipped: 'muted',
};

export default function ApprovalsIndex({
    filters,
    tabs,
    items,
    selected,
}: {
    filters: { type: string };
    tabs: Tab[];
    items: Item[];
    selected: Selected | null;
}) {
    function open(query: { type?: string; step?: number }) {
        router.get(
            index({ query: { type: filters.type, ...query } }).url,
            {},
            { preserveScroll: true, preserveState: true },
        );
    }

    return (
        <AppLayout
            title="Approvals"
            breadcrumbs={[{ label: 'Purchasing' }, { label: 'Approvals' }]}
        >
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Approvals
                </h1>
                <p className="text-sm text-muted-foreground">
                    Purchase requests, POs, amendments and returns next to
                    inventory approvals.
                </p>
            </div>

            <div
                role="tablist"
                aria-label="Document type"
                className="flex flex-wrap gap-2"
            >
                {tabs.map((tab) => (
                    <button
                        key={tab.value}
                        type="button"
                        role="tab"
                        aria-selected={filters.type === tab.value}
                        onClick={() => open({ type: tab.value })}
                        className={
                            'flex items-center gap-1.5 rounded-full border px-3 py-1 text-sm ' +
                            (filters.type === tab.value
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-border hover:bg-muted/60')
                        }
                    >
                        {tab.label}
                        <span
                            className={
                                'text-xs ' +
                                (filters.type === tab.value
                                    ? 'opacity-80'
                                    : 'text-muted-foreground')
                            }
                        >
                            {tab.count}
                        </span>
                    </button>
                ))}
            </div>

            {items.length === 0 ? (
                <div className="grid place-items-center gap-1 rounded-lg border border-dashed border-border px-6 py-14 text-center">
                    <p className="font-medium">Nothing waiting for you</p>
                    <p className="max-w-md text-sm text-muted-foreground">
                        Purchase requests, purchase orders and returns that need
                        your approval show up here.
                    </p>
                </div>
            ) : (
                <div className="grid gap-4 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Document</TableHead>
                                    <TableHead scope="col">Summary</TableHead>
                                    <TableHead
                                        scope="col"
                                        className="text-right"
                                    >
                                        Amount
                                    </TableHead>
                                    <TableHead scope="col">Step</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {items.map((item) => {
                                    const active =
                                        selected?.step_id === item.step_id;

                                    return (
                                        <TableRow
                                            key={item.step_id}
                                            data-state={
                                                active ? 'selected' : undefined
                                            }
                                        >
                                            <TableCell>
                                                <button
                                                    type="button"
                                                    onClick={() =>
                                                        open({
                                                            step: item.step_id,
                                                        })
                                                    }
                                                    className="text-left font-medium hover:underline"
                                                    aria-current={
                                                        active
                                                            ? 'true'
                                                            : undefined
                                                    }
                                                >
                                                    {item.label}
                                                    {item.revision > 1 &&
                                                        ' Rev ' + item.revision}
                                                </button>
                                                <p className="text-xs text-muted-foreground">
                                                    {item.document_type_label}
                                                </p>
                                            </TableCell>
                                            <TableCell className="text-muted-foreground">
                                                {[
                                                    item.department,
                                                    item.requested_by,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' · ') || '—'}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {item.amount === null
                                                    ? '—'
                                                    : peso(item.amount)}
                                            </TableCell>
                                            <TableCell>
                                                Step {item.step} of{' '}
                                                {item.steps_total}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                    {selected && (
                        <DetailPanel key={selected.step_id} item={selected} />
                    )}
                </div>
            )}

            <p className="text-xs text-muted-foreground">
                One inbox for every module. You never see documents you created,
                and amendments after Sent come back here as a new revision.
            </p>
        </AppLayout>
    );
}

function DetailPanel({ item }: { item: Selected }) {
    const form = useForm({ comment: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const ruleText = item.steps
        .map((step) => step.role_name ?? 'Any approver')
        .join(', then ');

    return (
        <section
            aria-labelledby="approval-detail"
            className="grid content-start gap-4 rounded-lg border border-border p-4"
        >
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <h2 id="approval-detail" className="font-semibold">
                        <Link href={item.url} className="hover:underline">
                            {item.label}
                        </Link>
                    </h2>
                    <p className="text-xs text-muted-foreground">
                        {item.document_type_label}
                        {item.revision > 1 && ' · Rev ' + item.revision}
                    </p>
                </div>
                <StatusBadge tone="warning">For approval</StatusBadge>
            </div>

            <ol className="grid gap-2 text-sm">
                <li className="flex items-center justify-between gap-2">
                    <span>
                        <span className="font-medium">
                            {item.requested_by ?? 'Unknown'}
                        </span>{' '}
                        <span className="text-muted-foreground">Requested</span>
                    </span>
                </li>
                {item.steps.map((step) => (
                    <li
                        key={step.step}
                        className="flex items-center justify-between gap-2"
                    >
                        <span>
                            <span className="font-medium">
                                {step.approver_name ??
                                    (step.status === 'waiting'
                                        ? step.step === item.step
                                            ? 'You'
                                            : '—'
                                        : '—')}
                            </span>{' '}
                            <span className="text-muted-foreground">
                                {step.role_name ?? 'Any approver'}
                                {step.acted_at &&
                                    ' · ' + formatDate(step.acted_at)}
                            </span>
                            {step.comment && (
                                <span className="block text-xs text-muted-foreground">
                                    “{step.comment}”
                                </span>
                            )}
                        </span>
                        <StatusBadge tone={stepTones[step.status] ?? 'muted'}>
                            {step.status_label}
                        </StatusBadge>
                    </li>
                ))}
            </ol>

            <dl className="grid gap-1 text-sm sm:grid-cols-[6rem_1fr]">
                <dt className="text-muted-foreground">Amount</dt>
                <dd className="tabular-nums">
                    {item.amount === null ? '—' : peso(item.amount)}
                </dd>
                <dt className="text-muted-foreground">Department</dt>
                <dd>{item.department ?? 'Any department'}</dd>
                <dt className="text-muted-foreground">Rule</dt>
                <dd>{ruleText}</dd>
            </dl>

            <form
                noValidate
                onSubmit={(event) => event.preventDefault()}
                className="grid gap-2"
            >
                <Label htmlFor="approval-comment">Comment</Label>
                <textarea
                    id="approval-comment"
                    rows={3}
                    maxLength={1000}
                    value={form.data.comment}
                    onChange={(event) => {
                        form.setData('comment', event.target.value);
                        form.clearErrors();
                    }}
                    placeholder="Required when rejecting"
                    className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-muted/50"
                    aria-invalid={Boolean(errors.comment)}
                    aria-describedby={
                        errors.comment ? 'approval-comment-error' : undefined
                    }
                />
                <FieldError
                    id="approval-comment-error"
                    message={errors.comment ?? errors.approval}
                />
                <div className="flex justify-end gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        disabled={form.processing}
                        onClick={() =>
                            form.submit(reject(item.step_id), {
                                preserveScroll: true,
                            })
                        }
                    >
                        Reject
                    </Button>
                    <Button
                        type="button"
                        size="sm"
                        disabled={form.processing}
                        onClick={() =>
                            form.submit(approve(item.step_id), {
                                preserveScroll: true,
                            })
                        }
                    >
                        Approve
                    </Button>
                </div>
            </form>
        </section>
    );
}
