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
import { store } from '@/routes/purchasing/orders/receive';
import type { ReceiveGoodsProps, ReceiveLine } from '@/types/purchase-orders';

type Row = {
    key: string;
    purchase_order_line_id: number;
    qty: string;
    uom_id: string;
    to_location_id: string;
    lot_no: string;
    expiry_date: string;
    serial_no: string;
};

type ReceiveForm = {
    posting_date: string;
    notes: string;
    idempotency_key: string;
    post: boolean;
    lines: Row[];
};

let rowSeq = 0;

function newRow(line: ReceiveLine, location: number | null, qty: string): Row {
    rowSeq += 1;

    return {
        key: 'row-' + rowSeq,
        purchase_order_line_id: line.id,
        qty,
        uom_id: String(line.uom_id),
        to_location_id: String(line.deliver_to_location_id ?? location ?? ''),
        lot_no: '',
        expiry_date: '',
        serial_no: '',
    };
}

/** Over the tolerance on this row alone (display hint; the server checks the cumulative qty). */
function overTolerance(
    row: Row,
    line: ReceiveLine,
    tolerancePct: string,
): boolean {
    const qty = Number(row.qty);

    if (!row.qty || Number.isNaN(qty) || String(line.uom_id) !== row.uom_id) {
        return false;
    }

    return qty > Number(line.open) * (1 + Number(tolerancePct) / 100);
}

export default function ReceiveGoods({
    order,
    lines,
    locations,
    defaults,
    tolerancePct,
    idempotencyKey,
    can,
}: ReceiveGoodsProps) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const form = useForm<ReceiveForm>({
        posting_date: defaults.posting_date,
        notes: '',
        idempotency_key: idempotencyKey,
        post: false,
        lines: lines.map((line) =>
            newRow(
                line,
                defaults.location_id,
                line.tracking === 'serial' ? '1' : line.open,
            ),
        ),
    });
    const byId = new Map(lines.map((line) => [line.id, line]));
    const locationOptions = locations.map((location) => ({
        value: String(location.id),
        label: location.label,
    }));

    function setRow(position: number, patch: Partial<Row>) {
        form.setData(
            'lines',
            form.data.lines.map((row, at) =>
                at === position ? { ...row, ...patch } : row,
            ),
        );
    }

    function split(position: number) {
        const row = form.data.lines[position];
        const line = byId.get(row.purchase_order_line_id);

        if (!line) {
            return;
        }

        const copy = {
            ...newRow(line, defaults.location_id, ''),
            uom_id: row.uom_id,
            to_location_id: row.to_location_id,
        };
        const next = [...form.data.lines];
        next.splice(position + 1, 0, copy);
        form.setData('lines', next);
    }

    function remove(position: number) {
        form.setData(
            'lines',
            form.data.lines.filter((_, at) => at !== position),
        );
    }

    function send(post: boolean) {
        form.transform((values) => ({
            ...values,
            post,
            lines: values.lines.map((row) => ({
                purchase_order_line_id: row.purchase_order_line_id,
                qty: row.qty,
                uom_id: row.uom_id,
                to_location_id: row.to_location_id,
                lot_no: row.lot_no,
                expiry_date: row.expiry_date,
                serial_no: row.serial_no,
            })),
        }));
        form.submit(store(order.id), { preserveScroll: true });
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        send(false);
    }

    return (
        <AppLayout
            title={'Receive goods · ' + order.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase orders', href: index().url },
                { label: order.number, href: show(order.id).url },
                { label: 'Receive goods' },
            ]}
        >
            <form onSubmit={save} noValidate className="grid max-w-6xl gap-6">
                <PageHeader
                    title="Receive goods"
                    subtitle={
                        <>
                            {order.number} · {order.supplier_name ?? '—'} ·{' '}
                            {order.status_label}. Saving creates a goods receipt
                            draft at the purchase order price; posting moves the
                            stock and updates the order.
                        </>
                    }
                    actions={
                        <>
                            <Button asChild variant="outline" size="sm">
                                <Link href={show(order.id).url}>Back</Link>
                            </Button>
                            <Button
                                type="submit"
                                variant="outline"
                                size="sm"
                                disabled={form.processing}
                            >
                                Save draft
                            </Button>
                            {can.post && (
                                <Button
                                    type="button"
                                    size="sm"
                                    disabled={form.processing}
                                    onClick={() => send(true)}
                                >
                                    Save and post
                                </Button>
                            )}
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

                <div className="grid gap-4 sm:grid-cols-[12rem_1fr]">
                    <div className="grid gap-1.5">
                        <Label htmlFor="posting_date">Receipt date</Label>
                        <Input
                            id="posting_date"
                            type="date"
                            className={fieldStyle}
                            value={form.data.posting_date}
                            aria-invalid={Boolean(errors.posting_date)}
                            onChange={(event) =>
                                form.setData('posting_date', event.target.value)
                            }
                        />
                        <FieldError message={errors.posting_date} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="notes">
                            Notes (delivery receipt no., condition)
                        </Label>
                        <Input
                            id="notes"
                            className={fieldStyle}
                            value={form.data.notes}
                            maxLength={1000}
                            aria-invalid={Boolean(errors.notes)}
                            onChange={(event) =>
                                form.setData('notes', event.target.value)
                            }
                        />
                        <FieldError message={errors.notes} />
                    </div>
                </div>

                <section aria-labelledby="receive-lines" className="grid gap-2">
                    <h2
                        id="receive-lines"
                        className="text-[15px] font-semibold"
                    >
                        Open stock lines
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Leave the qty blank to skip a line. Split a line to
                        receive it in several lots, serial numbers or locations.
                        Up to {tolerancePct}% over the ordered qty is accepted.
                    </p>
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Open
                                    </TableHead>
                                    <TableHead scope="col">Qty</TableHead>
                                    <TableHead scope="col">Unit</TableHead>
                                    <TableHead scope="col">
                                        Deliver to
                                    </TableHead>
                                    <TableHead scope="col">
                                        Lot / serial
                                    </TableHead>
                                    <TableHead scope="col">Expiry</TableHead>
                                    {can.view_prices && (
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Unit cost (₱)
                                        </TableHead>
                                    )}
                                    <TableHead scope="col">
                                        <span className="sr-only">Actions</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {form.data.lines.map((row, position) => {
                                    const line = byId.get(
                                        row.purchase_order_line_id,
                                    );

                                    if (!line) {
                                        return null;
                                    }

                                    const field = (name: string) =>
                                        errors[
                                            'lines.' + position + '.' + name
                                        ];
                                    const first =
                                        position === 0 ||
                                        form.data.lines[position - 1]
                                            .purchase_order_line_id !== line.id;
                                    const siblings = form.data.lines.filter(
                                        (other) =>
                                            other.purchase_order_line_id ===
                                            line.id,
                                    ).length;
                                    const rowLabel =
                                        ', line ' +
                                        line.line_no +
                                        (siblings > 1
                                            ? ' row ' + (position + 1)
                                            : '');

                                    return (
                                        <TableRow key={row.key}>
                                            <TableCell className="min-w-48 align-top">
                                                {first ? (
                                                    <>
                                                        <p className="font-medium">
                                                            {line.item_label}
                                                        </p>
                                                        <p className="text-xs text-muted-foreground">
                                                            Line {line.line_no}{' '}
                                                            · ordered{' '}
                                                            {line.ordered}{' '}
                                                            {line.unit},
                                                            received{' '}
                                                            {line.received}
                                                        </p>
                                                    </>
                                                ) : (
                                                    <p className="text-xs text-muted-foreground">
                                                        ↳ more of line{' '}
                                                        {line.line_no}
                                                    </p>
                                                )}
                                                <FieldError
                                                    message={field(
                                                        'purchase_order_line_id',
                                                    )}
                                                />
                                                <FieldError
                                                    message={field('item_id')}
                                                />
                                            </TableCell>
                                            <TableCell
                                                className={
                                                    numCell + ' align-top'
                                                }
                                            >
                                                {first
                                                    ? line.open +
                                                      ' ' +
                                                      line.unit
                                                    : ''}
                                            </TableCell>
                                            <TableCell className="min-w-28 align-top">
                                                <Input
                                                    inputMode="decimal"
                                                    aria-label={
                                                        'Qty' + rowLabel
                                                    }
                                                    className={fieldStyle}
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
                                                {!field('qty') &&
                                                    overTolerance(
                                                        row,
                                                        line,
                                                        tolerancePct,
                                                    ) && (
                                                        <p className="text-xs text-amber-700 dark:text-amber-300">
                                                            Over the{' '}
                                                            {tolerancePct}%
                                                            tolerance.
                                                        </p>
                                                    )}
                                            </TableCell>
                                            <TableCell className="min-w-28 align-top">
                                                <SelectBox
                                                    label={'Unit' + rowLabel}
                                                    value={row.uom_id}
                                                    onChange={(value) =>
                                                        setRow(position, {
                                                            uom_id: value,
                                                        })
                                                    }
                                                    invalid={Boolean(
                                                        field('uom_id'),
                                                    )}
                                                    options={line.uoms.map(
                                                        (uom) => ({
                                                            value: String(
                                                                uom.id,
                                                            ),
                                                            label: uom.symbol,
                                                        }),
                                                    )}
                                                />
                                                <FieldError
                                                    message={field('uom_id')}
                                                />
                                            </TableCell>
                                            <TableCell className="min-w-44 align-top">
                                                <SelectBox
                                                    label={
                                                        'Deliver to' + rowLabel
                                                    }
                                                    value={row.to_location_id}
                                                    placeholder="Choose a location"
                                                    onChange={(value) =>
                                                        setRow(position, {
                                                            to_location_id:
                                                                value,
                                                        })
                                                    }
                                                    invalid={Boolean(
                                                        field('to_location_id'),
                                                    )}
                                                    options={locationOptions}
                                                />
                                                <FieldError
                                                    message={field(
                                                        'to_location_id',
                                                    )}
                                                />
                                            </TableCell>
                                            <TableCell className="min-w-40 align-top">
                                                {line.tracking === 'none' ? (
                                                    <span className="text-sm text-muted-foreground">
                                                        Not tracked
                                                    </span>
                                                ) : (
                                                    <>
                                                        <Input
                                                            aria-label={
                                                                (line.tracking ===
                                                                'serial'
                                                                    ? 'Serial number'
                                                                    : 'Lot') +
                                                                rowLabel
                                                            }
                                                            placeholder={
                                                                line.tracking ===
                                                                'serial'
                                                                    ? 'Serial no.'
                                                                    : 'Lot no.'
                                                            }
                                                            maxLength={64}
                                                            className={
                                                                fieldStyle
                                                            }
                                                            value={
                                                                line.tracking ===
                                                                'serial'
                                                                    ? row.serial_no
                                                                    : row.lot_no
                                                            }
                                                            aria-invalid={Boolean(
                                                                field(
                                                                    'lot_no',
                                                                ) ||
                                                                field(
                                                                    'serial_no',
                                                                ),
                                                            )}
                                                            onChange={(event) =>
                                                                setRow(
                                                                    position,
                                                                    line.tracking ===
                                                                        'serial'
                                                                        ? {
                                                                              serial_no:
                                                                                  event
                                                                                      .target
                                                                                      .value,
                                                                          }
                                                                        : {
                                                                              lot_no: event
                                                                                  .target
                                                                                  .value,
                                                                          },
                                                                )
                                                            }
                                                        />
                                                        <FieldError
                                                            message={
                                                                field(
                                                                    'lot_no',
                                                                ) ??
                                                                field(
                                                                    'serial_no',
                                                                )
                                                            }
                                                        />
                                                    </>
                                                )}
                                            </TableCell>
                                            <TableCell className="min-w-40 align-top">
                                                {line.tracking === 'lot' &&
                                                line.has_expiry ? (
                                                    <>
                                                        <Input
                                                            type="date"
                                                            aria-label={
                                                                'Expiry' +
                                                                rowLabel
                                                            }
                                                            className={
                                                                fieldStyle
                                                            }
                                                            value={
                                                                row.expiry_date
                                                            }
                                                            aria-invalid={Boolean(
                                                                field(
                                                                    'expiry_date',
                                                                ),
                                                            )}
                                                            onChange={(event) =>
                                                                setRow(
                                                                    position,
                                                                    {
                                                                        expiry_date:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                        <FieldError
                                                            message={field(
                                                                'expiry_date',
                                                            )}
                                                        />
                                                    </>
                                                ) : (
                                                    <span className="text-sm text-muted-foreground">
                                                        —
                                                    </span>
                                                )}
                                            </TableCell>
                                            {can.view_prices && (
                                                <TableCell
                                                    className={
                                                        numCell + ' align-top'
                                                    }
                                                >
                                                    {first
                                                        ? (line.unit_cost ??
                                                              '—') +
                                                          ' / ' +
                                                          line.unit
                                                        : ''}
                                                </TableCell>
                                            )}
                                            <TableCell className="align-top whitespace-nowrap">
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        split(position)
                                                    }
                                                >
                                                    Split
                                                </Button>
                                                {!first && (
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() =>
                                                            remove(position)
                                                        }
                                                    >
                                                        Remove
                                                    </Button>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                    {order.currency !== 'PHP' && (
                        <p className="text-xs text-muted-foreground">
                            Unit costs are in pesos at the order's rate (
                            {order.currency} @ {order.fx_rate}), net of VAT.
                        </p>
                    )}
                </section>
            </form>
        </AppLayout>
    );
}
