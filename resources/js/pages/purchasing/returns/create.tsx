import { Link, useForm, usePage } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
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
import { index, show } from '@/routes/purchasing/orders';
import { store } from '@/routes/purchasing/returns';
import type { VendorReturnCreateProps } from '@/types/vendor-returns';

type Row = {
    stock_document_line_id: number;
    qty: string;
    from_location_id: string;
    reason_code_id: string;
};

type ReturnForm = {
    settlement: string;
    reason: string;
    lines: Row[];
};

const NO_REASON = 'none';

export default function CreateReturn({
    order,
    lines,
    dropship = false,
    locations,
    reasonCodes,
    settlements,
    can,
}: VendorReturnCreateProps) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const form = useForm<ReturnForm>({
        settlement: 'debit_memo',
        reason: '',
        lines: lines.map((line) => ({
            stock_document_line_id: line.id,
            qty: '',
            from_location_id: String(line.location_id ?? ''),
            reason_code_id: NO_REASON,
        })),
    });
    const locationOptions = locations.map((location) => ({
        value: String(location.id),
        label: location.label,
    }));
    const reasonOptions = [
        { value: NO_REASON, label: 'No reason code' },
        ...reasonCodes.map((code) => ({
            value: String(code.id),
            label: code.label,
        })),
    ];

    function setRow(position: number, patch: Partial<Row>) {
        form.setData(
            'lines',
            form.data.lines.map((row, at) =>
                at === position ? { ...row, ...patch } : row,
            ),
        );
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            ...values,
            lines: values.lines.map((row) => ({
                ...row,
                reason_code_id:
                    row.reason_code_id === NO_REASON ? '' : row.reason_code_id,
            })),
        }));
        form.submit(store(order.id), { preserveScroll: true });
    }

    return (
        <AppLayout
            title={'Return to vendor · ' + order.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase orders', href: index().url },
                { label: order.number, href: show(order.id).url },
                { label: 'Return to vendor' },
            ]}
        >
            <form onSubmit={save} noValidate className="grid max-w-6xl gap-6">
                <PageHeader
                    title="Return to vendor"
                    subtitle={
                        <>
                            {order.number} · {order.supplier ?? '—'} ·{' '}
                            {order.status_label}. Saving creates a draft; submit
                            it for approval, then ship the goods back.
                        </>
                    }
                    actions={
                        <>
                            <Button asChild variant="outline" size="sm">
                                <Link href={show(order.id).url}>Back</Link>
                            </Button>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={form.processing}
                            >
                                Save draft
                            </Button>
                        </>
                    }
                />

                {(errors.document || errors.lines) && (
                    <p
                        role="alert"
                        className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {errors.document ?? errors.lines}
                    </p>
                )}

                <div className="grid gap-4 sm:grid-cols-[16rem_1fr]">
                    <div className="grid gap-1.5">
                        <Label htmlFor="settlement">Settlement</Label>
                        <SelectBox
                            id="settlement"
                            value={form.data.settlement}
                            onChange={(value) =>
                                form.setData('settlement', value)
                            }
                            options={settlements
                                .filter(
                                    (option) =>
                                        option.allowed ||
                                        option.value === form.data.settlement,
                                )
                                .map((option) => ({
                                    value: option.value,
                                    label: option.label + ' · ' + option.help,
                                }))}
                            invalid={Boolean(errors.settlement)}
                        />
                        <FieldError message={errors.settlement} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="reason">Reason for the return</Label>
                        <Input
                            id="reason"
                            className={fieldStyle}
                            value={form.data.reason}
                            maxLength={1000}
                            aria-invalid={Boolean(errors.reason)}
                            onChange={(event) =>
                                form.setData('reason', event.target.value)
                            }
                        />
                        <FieldError message={errors.reason} />
                    </div>
                </div>

                <section aria-labelledby="return-lines" className="grid gap-2">
                    <h2 id="return-lines" className="text-[15px] font-semibold">
                        Received lines
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Enter a qty on each line to return; leave it blank to
                        skip the line. You can return at most what the receipt
                        line received, less what other returns already take.
                    </p>
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Receipt</TableHead>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col">Lot</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Can return
                                    </TableHead>
                                    <TableHead scope="col">Qty</TableHead>
                                    <TableHead scope="col">From</TableHead>
                                    <TableHead scope="col">
                                        Reason code
                                    </TableHead>
                                    {can.view_prices && (
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Unit cost (₱)
                                        </TableHead>
                                    )}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {lines.map((line, position) => {
                                    const row = form.data.lines[position];
                                    const field = (name: string) =>
                                        errors[
                                            'lines.' + position + '.' + name
                                        ];

                                    return (
                                        <TableRow key={line.id}>
                                            <TableCell className="align-top tabular-nums">
                                                {line.receipt}
                                            </TableCell>
                                            <TableCell className="min-w-48 align-top">
                                                {line.item}
                                            </TableCell>
                                            <TableCell className="align-top">
                                                {line.lot_no ?? '—'}
                                            </TableCell>
                                            <TableCell
                                                className={
                                                    numCell + ' align-top'
                                                }
                                            >
                                                {line.available} {line.unit}
                                            </TableCell>
                                            <TableCell className="align-top">
                                                <Input
                                                    inputMode="decimal"
                                                    aria-label={
                                                        'Qty to return from ' +
                                                        line.receipt +
                                                        ', ' +
                                                        line.item
                                                    }
                                                    className={
                                                        fieldStyle +
                                                        ' w-24 text-right tabular-nums'
                                                    }
                                                    value={row.qty}
                                                    aria-invalid={Boolean(
                                                        field('qty'),
                                                    )}
                                                    onChange={(event) =>
                                                        setRow(position, {
                                                            qty: event.target
                                                                .value,
                                                        })
                                                    }
                                                />
                                                <FieldError
                                                    message={field('qty')}
                                                />
                                            </TableCell>
                                            <TableCell className="min-w-44 align-top">
                                                {dropship ? (
                                                    <span className="text-muted-foreground">
                                                        Customer (drop-ship)
                                                    </span>
                                                ) : (
                                                    <SelectBox
                                                        value={
                                                            row.from_location_id
                                                        }
                                                        onChange={(value) =>
                                                            setRow(position, {
                                                                from_location_id:
                                                                    value,
                                                            })
                                                        }
                                                        options={
                                                            locationOptions
                                                        }
                                                        label={
                                                            'Return from, ' +
                                                            line.receipt
                                                        }
                                                        invalid={Boolean(
                                                            field(
                                                                'from_location_id',
                                                            ),
                                                        )}
                                                    />
                                                )}
                                                <FieldError
                                                    message={field(
                                                        'from_location_id',
                                                    )}
                                                />
                                            </TableCell>
                                            <TableCell className="min-w-44 align-top">
                                                <SelectBox
                                                    value={row.reason_code_id}
                                                    onChange={(value) =>
                                                        setRow(position, {
                                                            reason_code_id:
                                                                value,
                                                        })
                                                    }
                                                    options={reasonOptions}
                                                    label={
                                                        'Reason code, ' +
                                                        line.receipt
                                                    }
                                                />
                                            </TableCell>
                                            {can.view_prices && (
                                                <TableCell
                                                    className={
                                                        numCell + ' align-top'
                                                    }
                                                >
                                                    {line.unit_cost}
                                                </TableCell>
                                            )}
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                </section>
            </form>
        </AppLayout>
    );
}
