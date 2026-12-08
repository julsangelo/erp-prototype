import { Link, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import { ConfirmButton, PageHeader } from '@/components/inventory/shared';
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
import { quoteTones, rfqTones } from '@/lib/sourcing';
import { show as orderShow } from '@/routes/purchasing/orders';
import { show as requestShow } from '@/routes/purchasing/requests';
import {
    cancel,
    close,
    compare,
    decline,
    edit,
    exportMethod,
    index,
    reply,
    send,
} from '@/routes/purchasing/rfqs';
import type { RfqQuoteView, RfqShowProps } from '@/types/sourcing';
import FieldError from '../field-error';
import { fieldStyle, formatDate } from '../format';
import ReasonForm from '../reason-form';

type ReplyForm = {
    currency: string;
    fx_rate: string;
    lead_time_days: string;
    payment_terms_days: string;
    valid_until: string;
    notes: string;
    lines: { rfq_line_id: number; unit_price: string; min_qty: string }[];
};

function ReplyEntry({
    rfqId,
    quote,
    lines,
    multiCurrency,
    rfqCurrency,
}: {
    rfqId: number;
    quote: RfqQuoteView;
    lines: RfqShowProps['rfq']['lines'];
    multiCurrency: boolean;
    rfqCurrency: string;
}) {
    const form = useForm<ReplyForm>({
        currency: multiCurrency ? quote.currency || rfqCurrency : '',
        fx_rate: quote.currency === 'PHP' ? '' : quote.fx_rate,
        lead_time_days: quote.lead_time_days?.toString() ?? '',
        payment_terms_days: quote.payment_terms_days?.toString() ?? '',
        valid_until: quote.valid_until ?? '',
        notes: quote.notes ?? '',
        lines: lines.map((line) => {
            const row = quote.lines.find(
                (entry) => entry.rfq_line_id === line.id,
            );

            return {
                rfq_line_id: line.id,
                unit_price: row?.unit_price ?? '',
                min_qty: row?.min_qty ?? '',
            };
        }),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const target = { rfq: rfqId, quote: quote.id };

    function setRow(position: number, change: Partial<ReplyForm['lines'][0]>) {
        form.setData(
            'lines',
            form.data.lines.map((row, at) =>
                at === position ? { ...row, ...change } : row,
            ),
        );
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            currency: multiCurrency ? data.currency : null,
            fx_rate:
                multiCurrency && data.currency !== 'PHP'
                    ? data.fx_rate || null
                    : null,
            lead_time_days: data.lead_time_days || null,
            payment_terms_days: data.payment_terms_days || null,
            valid_until: data.valid_until || null,
            notes: data.notes || null,
            lines: data.lines.map((row) => ({
                rfq_line_id: row.rfq_line_id,
                unit_price: row.unit_price === '' ? null : row.unit_price,
                min_qty: row.min_qty === '' ? null : row.min_qty,
            })),
        }));
        form.submit(reply(target), { preserveScroll: true });
    }

    return (
        <form
            onSubmit={save}
            className="grid gap-3 border-t border-border pt-3"
        >
            <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                {multiCurrency && (
                    <>
                        <div className="grid gap-1">
                            <Label htmlFor={'cur-' + quote.id}>Currency</Label>
                            <Input
                                id={'cur-' + quote.id}
                                value={form.data.currency}
                                maxLength={3}
                                onChange={(event) =>
                                    form.setData(
                                        'currency',
                                        event.target.value.toUpperCase(),
                                    )
                                }
                                className={fieldStyle}
                            />
                            <FieldError
                                id={'cur-err-' + quote.id}
                                message={errors.currency}
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor={'fx-' + quote.id}>
                                Rate to PHP
                            </Label>
                            <Input
                                id={'fx-' + quote.id}
                                inputMode="decimal"
                                value={form.data.fx_rate}
                                disabled={form.data.currency === 'PHP'}
                                onChange={(event) =>
                                    form.setData('fx_rate', event.target.value)
                                }
                                className={fieldStyle}
                            />
                            <FieldError
                                id={'fx-err-' + quote.id}
                                message={errors.fx_rate}
                            />
                        </div>
                    </>
                )}
                <div className="grid gap-1">
                    <Label htmlFor={'lead-' + quote.id}>Lead time (days)</Label>
                    <Input
                        id={'lead-' + quote.id}
                        inputMode="numeric"
                        value={form.data.lead_time_days}
                        onChange={(event) =>
                            form.setData('lead_time_days', event.target.value)
                        }
                        className={fieldStyle}
                    />
                </div>
                <div className="grid gap-1">
                    <Label htmlFor={'terms-' + quote.id}>
                        Payment terms (days)
                    </Label>
                    <Input
                        id={'terms-' + quote.id}
                        inputMode="numeric"
                        value={form.data.payment_terms_days}
                        onChange={(event) =>
                            form.setData(
                                'payment_terms_days',
                                event.target.value,
                            )
                        }
                        className={fieldStyle}
                    />
                </div>
                <div className="grid gap-1">
                    <Label htmlFor={'valid-' + quote.id}>Valid until</Label>
                    <Input
                        id={'valid-' + quote.id}
                        type="date"
                        value={form.data.valid_until}
                        onChange={(event) =>
                            form.setData('valid_until', event.target.value)
                        }
                        className={fieldStyle}
                    />
                </div>
            </div>
            <div className="grid gap-2">
                {lines.map((line, position) => (
                    <div
                        key={line.id}
                        className="grid items-end gap-3 sm:grid-cols-[1fr_9rem_9rem]"
                    >
                        <div className="text-sm">
                            <span className="font-medium">{line.item}</span>{' '}
                            <span className="text-muted-foreground tabular-nums">
                                {line.qty} {line.uom}
                            </span>
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor={`p-${quote.id}-${line.id}`}>
                                Unit price
                            </Label>
                            <Input
                                id={`p-${quote.id}-${line.id}`}
                                inputMode="decimal"
                                value={form.data.lines[position].unit_price}
                                onChange={(event) =>
                                    setRow(position, {
                                        unit_price: event.target.value,
                                    })
                                }
                                aria-invalid={Boolean(
                                    errors[`lines.${position}.unit_price`],
                                )}
                                className={fieldStyle + ' text-right'}
                            />
                            <FieldError
                                id={`p-err-${quote.id}-${line.id}`}
                                message={errors[`lines.${position}.unit_price`]}
                            />
                        </div>
                        <div className="grid gap-1">
                            <Label htmlFor={`m-${quote.id}-${line.id}`}>
                                Minimum qty
                            </Label>
                            <Input
                                id={`m-${quote.id}-${line.id}`}
                                inputMode="decimal"
                                value={form.data.lines[position].min_qty}
                                onChange={(event) =>
                                    setRow(position, {
                                        min_qty: event.target.value,
                                    })
                                }
                                className={fieldStyle + ' text-right'}
                            />
                        </div>
                    </div>
                ))}
                <FieldError
                    id={'lines-err-' + quote.id}
                    message={errors.lines}
                />
            </div>
            <div className="flex flex-wrap gap-2">
                <Button type="submit" size="sm" disabled={form.processing}>
                    Save reply
                </Button>
                {quote.status === 'invited' && (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            router.post(
                                decline(target).url,
                                {},
                                { preserveScroll: true },
                            )
                        }
                    >
                        Mark as declined
                    </Button>
                )}
            </div>
        </form>
    );
}

export default function RfqShow({ rfq, can, activity }: RfqShowProps) {
    const [open, setOpen] = useState<number | null>(null);
    const post = (url: string) =>
        router.post(url, {}, { preserveScroll: true });

    return (
        <AppLayout
            title={rfq.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'RFQs', href: index().url },
                { label: rfq.number },
            ]}
        >
            <PageHeader
                title={rfq.number}
                subtitle={
                    <span className="inline-flex flex-wrap items-center gap-2">
                        <StatusBadge tone={rfqTones[rfq.status]}>
                            {rfq.status_label}
                        </StatusBadge>
                        {rfq.created_by ? 'raised by ' + rfq.created_by : ''}
                        {rfq.reply_by
                            ? ' · replies by ' + formatDate(rfq.reply_by)
                            : ''}
                        {rfq.request && (
                            <>
                                {' · from '}
                                <Link
                                    href={requestShow(rfq.request.id).url}
                                    className="underline"
                                >
                                    {rfq.request.number}
                                </Link>
                            </>
                        )}
                        {rfq.order && (
                            <>
                                {' · '}
                                <Link
                                    href={orderShow(rfq.order.id).url}
                                    className="underline"
                                >
                                    {rfq.order.number}
                                </Link>
                            </>
                        )}
                    </span>
                }
                actions={
                    <>
                        {can.edit && (
                            <Button asChild variant="outline" size="sm">
                                <Link href={edit(rfq.id).url}>Edit</Link>
                            </Button>
                        )}
                        {can.send && (
                            <Button
                                size="sm"
                                onClick={() => post(send(rfq.id).url)}
                            >
                                Mark as sent
                            </Button>
                        )}
                        {can.close && (
                            <ConfirmButton
                                label="Close to replies"
                                title={'Close ' + rfq.number + '?'}
                                description="No more replies can be recorded. You can still compare and award."
                                variant="outline"
                                onConfirm={() => post(close(rfq.id).url)}
                            />
                        )}
                        <Button asChild variant="outline" size="sm">
                            <Link href={compare(rfq.id).url}>Compare</Link>
                        </Button>
                        <Button asChild variant="outline" size="sm">
                            <a href={exportMethod(rfq.id).url}>Download CSV</a>
                        </Button>
                    </>
                }
            />

            {rfq.status === 'cancelled' && (
                <p className="rounded-md border border-border px-4 py-3 text-sm">
                    Cancelled: {rfq.cancel_reason}
                </p>
            )}
            {rfq.notes && <p className="text-sm">{rfq.notes}</p>}

            <section aria-label="Lines" className="grid gap-2">
                <h2 className="text-lg font-semibold">Items</h2>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Description</TableHead>
                                <TableHead scope="col" className="text-right">
                                    Qty
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rfq.lines.map((line) => (
                                <TableRow key={line.id}>
                                    <TableCell>{line.item}</TableCell>
                                    <TableCell>
                                        {line.description ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-right tabular-nums">
                                        {line.qty} {line.uom}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            <section aria-label="Suppliers" className="grid gap-2">
                <h2 className="text-lg font-semibold">Suppliers</h2>
                {rfq.quotes.map((quote) => {
                    const canEnter =
                        can.reply &&
                        quote.status !== 'declined' &&
                        (can.view_prices || quote.status === 'invited');

                    return (
                        <div
                            key={quote.id}
                            className="grid gap-2 rounded-md border border-border p-4"
                        >
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-2">
                                    <span className="font-medium">
                                        {quote.supplier?.name}
                                    </span>
                                    <StatusBadge
                                        tone={quoteTones[quote.status]}
                                    >
                                        {quote.status_label}
                                    </StatusBadge>
                                </div>
                                {canEnter && (
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() =>
                                            setOpen(
                                                open === quote.id
                                                    ? null
                                                    : quote.id,
                                            )
                                        }
                                    >
                                        {quote.status === 'invited'
                                            ? 'Record reply'
                                            : 'Edit reply'}
                                    </Button>
                                )}
                            </div>
                            {quote.replied_at &&
                                quote.status !== 'declined' && (
                                    <p className="text-sm text-muted-foreground tabular-nums">
                                        Lead time {quote.lead_time_days ?? '—'}{' '}
                                        days · terms{' '}
                                        {quote.payment_terms_days ?? '—'} days ·
                                        valid until{' '}
                                        {formatDate(quote.valid_until)}
                                        {quote.currency !== 'PHP'
                                            ? ' · ' +
                                              quote.currency +
                                              ' @ ' +
                                              quote.fx_rate
                                            : ''}
                                    </p>
                                )}
                            {open === quote.id && canEnter && (
                                <ReplyEntry
                                    rfqId={rfq.id}
                                    quote={quote}
                                    lines={rfq.lines}
                                    multiCurrency={can.multi_currency}
                                    rfqCurrency={rfq.currency}
                                />
                            )}
                        </div>
                    );
                })}
            </section>

            {can.cancel && (
                <section aria-label="Cancel" className="grid gap-2">
                    <h2 className="text-lg font-semibold">
                        Cancel this request
                    </h2>
                    <ReasonForm
                        label="Reason for cancelling"
                        action={cancel(rfq.id)}
                        buttonLabel="Cancel RFQ"
                    />
                </section>
            )}

            <section aria-label="Activity" className="grid gap-2">
                <h2 className="text-lg font-semibold">Activity</h2>
                <ul className="grid gap-1 text-sm">
                    {activity.map((entry, position) => (
                        <li key={position} className="text-muted-foreground">
                            <span className="tabular-nums">
                                {entry.at
                                    ? formatDate(entry.at.slice(0, 10))
                                    : ''}
                            </span>{' '}
                            {entry.user}: {entry.description}
                        </li>
                    ))}
                </ul>
            </section>
        </AppLayout>
    );
}
