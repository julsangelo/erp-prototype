import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { numCell, SelectBox } from '@/components/inventory/shared';
import { ReasonButton } from '@/components/purchasing/invoice-parts';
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
import { matchTones } from '@/lib/supplier-invoices';
import { cn } from '@/lib/utils';
import { index } from '@/routes/purchasing/exceptions';
import {
    acceptDifference,
    debitMemo,
    hold,
    match,
    requestCreditMemo,
    show,
} from '@/routes/purchasing/invoices';
import { show as orderShow } from '@/routes/purchasing/orders';
import type {
    ExceptionDetail,
    ExceptionRow,
    MatchingExceptionsProps,
} from '@/types/supplier-invoices';

type Decision = 'credit_memo' | 'accept' | 'debit_memo';

export default function MatchingExceptions({
    type,
    types,
    total,
    rows,
    selected,
}: MatchingExceptionsProps) {
    const go = (query: { type?: string; invoice?: number }) =>
        router.get(
            index({
                query: {
                    type:
                        (query.type ?? type) === 'all'
                            ? undefined
                            : (query.type ?? type),
                    invoice: query.invoice,
                },
            }).url,
            {},
            { preserveScroll: true, preserveState: false },
        );

    return (
        <AppLayout
            title="Matching exceptions"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Matching exceptions' },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Matching exceptions
                        </h1>
                        {total > 0 && (
                            <StatusBadge tone="danger">
                                {total} on hold
                            </StatusBadge>
                        )}
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Supplier invoices that do not match the PO or what was
                        received.
                    </p>
                </div>
            </div>

            <div className="flex flex-wrap items-end gap-3">
                <div className="grid w-60 gap-1">
                    <span className="text-xs text-muted-foreground">Type</span>
                    <SelectBox
                        label="Type"
                        className="h-10"
                        value={type}
                        options={types}
                        onChange={(value) => go({ type: value })}
                    />
                </div>
                <p className="pb-2 text-sm text-muted-foreground">
                    Within tolerance invoices match by themselves.{' '}
                    {total === 1
                        ? 'Only this one needs a person.'
                        : 'Only these ' + total + ' need a person.'}
                </p>
            </div>

            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Invoice</TableHead>
                            <TableHead scope="col">Supplier</TableHead>
                            <TableHead scope="col">PO</TableHead>
                            <TableHead scope="col">Exception</TableHead>
                            <TableHead scope="col">Detail</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Over by
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <ExceptionTableRow
                                key={row.id}
                                row={row}
                                selected={selected?.id === row.id}
                                onSelect={() => go({ invoice: row.id })}
                            />
                        ))}
                        {rows.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={6}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    {type === 'all'
                                        ? 'No invoices need a decision. Everything matched.'
                                        : 'No exceptions of this type.'}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            {selected && <Detail key={selected.id} detail={selected} />}
        </AppLayout>
    );
}

function ExceptionTableRow({
    row,
    selected,
    onSelect,
}: {
    row: ExceptionRow;
    selected: boolean;
    onSelect: () => void;
}) {
    return (
        <TableRow
            aria-selected={selected}
            className={cn(selected && 'bg-muted/50')}
        >
            <TableCell>
                <button
                    type="button"
                    onClick={onSelect}
                    className="text-left font-mono text-xs whitespace-nowrap hover:underline"
                    aria-label={'Review ' + row.supplier_invoice_no}
                >
                    {row.supplier_invoice_no}
                </button>
                <span className="block text-xs text-muted-foreground tabular-nums">
                    {row.number}
                </span>
            </TableCell>
            <TableCell>{row.supplier}</TableCell>
            <TableCell>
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
            <TableCell>
                <div className="flex flex-wrap gap-1">
                    {row.exception_type && (
                        <StatusBadge tone={matchTones[row.exception_type]}>
                            {row.exception_type === 'no_receipt' &&
                            row.detail.startsWith('Service')
                                ? 'No acceptance'
                                : row.exception_label}
                        </StatusBadge>
                    )}
                    {row.status === 'on_hold' && (
                        <StatusBadge tone="warning">On hold</StatusBadge>
                    )}
                </div>
            </TableCell>
            <TableCell className="text-muted-foreground">
                {row.detail}
                {row.resolution && (
                    <span className="block text-xs">{row.resolution}</span>
                )}
            </TableCell>
            <TableCell className={numCell}>
                {row.over_by === null
                    ? '—'
                    : (row.exception_type === 'no_receipt' ? '₱' : '+₱') +
                      row.over_by}
            </TableCell>
        </TableRow>
    );
}

function Detail({ detail }: { detail: ExceptionDetail }) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const can = detail.can;
    const options: {
        value: Decision;
        label: string;
        hint: string;
        enabled: boolean;
    }[] = [
        {
            value: 'credit_memo',
            label: 'Ask supplier for a credit memo',
            hint: 'Invoice stays on hold',
            enabled: can.request_credit_memo,
        },
        {
            value: 'accept',
            label: 'Accept the difference',
            hint:
                can.accept_blocked ??
                'Needs purchasing.match.override; ' +
                    (detail.variance === null
                        ? 'the difference'
                        : '₱' + detail.variance) +
                    ' to price variance',
            enabled: can.accept_difference,
        },
        {
            value: 'debit_memo',
            label: 'Pay at PO price, debit memo the rest',
            hint:
                detail.debit_memo_total === null
                    ? 'Creates a debit memo for the over-billed amount incl. VAT'
                    : 'Creates DM for ₱' +
                      detail.debit_memo_total +
                      ' incl. VAT',
            enabled: can.debit_memo,
        },
    ];
    const [decision, setDecision] = useState<Decision | null>(
        options.find((option) => option.enabled)?.value ?? null,
    );
    const [busy, setBusy] = useState(false);

    function resolve() {
        const route =
            decision === 'credit_memo'
                ? requestCreditMemo(detail.id)
                : decision === 'accept'
                  ? acceptDifference(detail.id)
                  : decision === 'debit_memo'
                    ? debitMemo(detail.id)
                    : null;

        if (route === null) {
            return;
        }

        router.visit(route.url, {
            method: 'post',
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    }

    return (
        <div className="grid items-start gap-4 lg:grid-cols-2">
            <section className="grid min-w-0 gap-3 rounded-lg border border-border p-4">
                <div className="flex flex-wrap items-start justify-between gap-2">
                    <div>
                        <h2 className="text-[15px] font-semibold">
                            {detail.supplier_invoice_no} · {detail.match_mode}{' '}
                            check
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            Supplier rule: {detail.rule}
                        </p>
                    </div>
                    <Link
                        href={show(detail.id).url}
                        className="text-sm tabular-nums hover:underline"
                    >
                        {detail.number}
                    </Link>
                </div>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Line</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    PO
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Received
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Invoice
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Difference
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {detail.rows.map((row) => (
                                <TableRow key={row.key}>
                                    <TableCell>{row.label}</TableCell>
                                    <TableCell className={numCell}>
                                        {row.po ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.received ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.invoice ?? '—'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.difference === null ? (
                                            <span className="text-green-700 dark:text-green-400">
                                                OK
                                            </span>
                                        ) : (
                                            <span className="text-red-700 dark:text-red-400">
                                                {row.difference}
                                            </span>
                                        )}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                {detail.hold_reason && (
                    <p className="text-sm text-amber-800 dark:text-amber-300">
                        On hold: {detail.hold_reason}
                    </p>
                )}
            </section>

            <section className="grid gap-3 rounded-lg border border-border p-4">
                <h2 className="text-[15px] font-semibold">Decision</h2>
                {errors.document && (
                    <p role="alert" className="text-sm text-destructive">
                        {errors.document}
                    </p>
                )}
                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm text-muted-foreground">
                        Resolve
                    </legend>
                    {options.map((option) => (
                        <label
                            key={option.value}
                            className={cn(
                                'flex gap-3 rounded-md border border-border px-3 py-2 text-sm',
                                option.enabled
                                    ? 'cursor-pointer has-checked:border-primary'
                                    : 'opacity-60',
                            )}
                        >
                            <input
                                type="radio"
                                name="decision"
                                value={option.value}
                                checked={decision === option.value}
                                disabled={!option.enabled}
                                onChange={() => setDecision(option.value)}
                                className="mt-0.5"
                            />
                            <span className="grid">
                                <span className="font-medium">
                                    {option.label}
                                </span>
                                <span className="text-xs text-muted-foreground">
                                    {option.hint}
                                </span>
                            </span>
                        </label>
                    ))}
                </fieldset>
                {detail.exception_type === 'no_receipt' && (
                    <p className="text-xs text-muted-foreground">
                        Nothing was received or accepted for part of this
                        invoice. Hold it, or match it again once the receipt is
                        posted.
                    </p>
                )}
                <div className="flex flex-wrap justify-end gap-2">
                    {can.match && (
                        <Button
                            size="sm"
                            variant="ghost"
                            disabled={busy}
                            onClick={() =>
                                router.visit(match(detail.id).url, {
                                    method: 'post',
                                    preserveScroll: true,
                                })
                            }
                        >
                            Match again
                        </Button>
                    )}
                    {can.hold && (
                        <ReasonButton
                            id="hold-reason"
                            label="Hold invoice"
                            title={'Hold ' + detail.supplier_invoice_no + '?'}
                            description="The invoice cannot be posted while it is on hold."
                            route={hold(detail.id)}
                        />
                    )}
                    <Button
                        size="sm"
                        disabled={busy || decision === null}
                        onClick={resolve}
                    >
                        Resolve
                    </Button>
                </div>
            </section>
        </div>
    );
}
