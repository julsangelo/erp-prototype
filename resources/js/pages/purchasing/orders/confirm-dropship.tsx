import { Link, useForm, usePage } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    numCell,
    PageHeader,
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
import { store } from '@/routes/purchasing/orders/dropship';
import type { DropshipConfirmProps } from '@/types/dropship';

type Row = {
    purchase_order_line_id: number;
    qty: string;
    lot_no: string;
};

type ConfirmForm = {
    delivered_on: string;
    received_by_name: string;
    supplier_dr_no: string;
    photo: File | null;
    idempotency_key: string;
    lines: Row[];
};

export default function ConfirmDropshipDelivery({
    order,
    lines,
    defaults,
    tolerancePct,
    idempotencyKey,
    can,
}: DropshipConfirmProps) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const form = useForm<ConfirmForm>({
        delivered_on: defaults.delivered_on,
        received_by_name: '',
        supplier_dr_no: '',
        photo: null,
        idempotency_key: idempotencyKey,
        lines: lines.map((line) => ({
            purchase_order_line_id: line.id,
            qty: line.open,
            lot_no: '',
        })),
    });

    function setRow(position: number, patch: Partial<Row>) {
        form.setData(
            'lines',
            form.data.lines.map((row, at) =>
                at === position ? { ...row, ...patch } : row,
            ),
        );
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(store(order.id), {
            preserveScroll: true,
            forceFormData: true,
        });
    }

    return (
        <AppLayout
            title={'Confirm delivery · ' + order.number}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase orders', href: index().url },
                { label: order.number, href: show(order.id).url },
                { label: 'Confirm delivery' },
            ]}
        >
            <form onSubmit={submit} noValidate className="grid max-w-5xl gap-6">
                <PageHeader
                    title="Confirm delivery to customer"
                    subtitle={
                        <>
                            {order.number} · {order.supplier_name ?? '—'} ·{' '}
                            {order.status_label}. The supplier delivered
                            straight to {order.customer_name ?? 'the customer'}
                            {order.customer_ref
                                ? ' (customer PO ' + order.customer_ref + ')'
                                : ''}
                            . Confirming posts a drop-ship document at the
                            purchase order price (drop-ship clearing against
                            GRNI); no stock moves.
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
                                Confirm delivery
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

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="grid gap-1.5">
                        <Label htmlFor="delivered_on">Delivered on</Label>
                        <Input
                            id="delivered_on"
                            type="date"
                            className={fieldStyle}
                            value={form.data.delivered_on}
                            aria-invalid={Boolean(errors.delivered_on)}
                            onChange={(event) =>
                                form.setData('delivered_on', event.target.value)
                            }
                        />
                        <FieldError message={errors.delivered_on} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="supplier_dr_no">Supplier DR no.</Label>
                        <Input
                            id="supplier_dr_no"
                            className={fieldStyle}
                            value={form.data.supplier_dr_no}
                            maxLength={100}
                            aria-invalid={Boolean(errors.supplier_dr_no)}
                            onChange={(event) =>
                                form.setData(
                                    'supplier_dr_no',
                                    event.target.value,
                                )
                            }
                        />
                        <FieldError message={errors.supplier_dr_no} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="received_by_name">
                            Received by (at the customer)
                        </Label>
                        <Input
                            id="received_by_name"
                            className={fieldStyle}
                            value={form.data.received_by_name}
                            maxLength={150}
                            aria-invalid={Boolean(errors.received_by_name)}
                            onChange={(event) =>
                                form.setData(
                                    'received_by_name',
                                    event.target.value,
                                )
                            }
                        />
                        <FieldError message={errors.received_by_name} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="photo">
                            Proof of delivery photo (optional)
                        </Label>
                        <Input
                            id="photo"
                            type="file"
                            accept="image/jpeg,image/png,image/webp"
                            className={fieldStyle}
                            aria-invalid={Boolean(errors.photo)}
                            onChange={(event) =>
                                form.setData(
                                    'photo',
                                    event.target.files?.[0] ?? null,
                                )
                            }
                        />
                        <FieldError message={errors.photo} />
                    </div>
                </div>

                <section
                    aria-labelledby="dropship-lines"
                    className="grid gap-2"
                >
                    <h2
                        id="dropship-lines"
                        className="text-[15px] font-semibold"
                    >
                        Delivered lines
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Enter what the supplier's DR shows was delivered; leave
                        the qty blank to skip a line. Up to {tolerancePct}% over
                        the ordered qty is accepted. Lot-tracked items need the
                        supplier's lot number.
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
                                    <TableHead scope="col">
                                        Supplier lot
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
                                            <TableCell className="min-w-48 align-top">
                                                <p className="font-medium">
                                                    {line.item_label}
                                                </p>
                                                <p className="text-xs text-muted-foreground">
                                                    Line {line.line_no} ·
                                                    ordered {line.ordered}{' '}
                                                    {line.unit}, delivered{' '}
                                                    {line.delivered}
                                                </p>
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
                                                {line.open} {line.unit}
                                            </TableCell>
                                            <TableCell className="min-w-28 align-top">
                                                <Input
                                                    inputMode="decimal"
                                                    aria-label={
                                                        'Delivered qty, line ' +
                                                        line.line_no
                                                    }
                                                    className={
                                                        fieldStyle +
                                                        ' w-28 text-right tabular-nums'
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
                                            <TableCell className="min-w-40 align-top">
                                                {line.lot_tracked ? (
                                                    <>
                                                        <Input
                                                            aria-label={
                                                                'Supplier lot, line ' +
                                                                line.line_no
                                                            }
                                                            className={
                                                                fieldStyle
                                                            }
                                                            value={row.lot_no}
                                                            maxLength={64}
                                                            aria-invalid={Boolean(
                                                                field('lot_no'),
                                                            )}
                                                            onChange={(event) =>
                                                                setRow(
                                                                    position,
                                                                    {
                                                                        lot_no: event
                                                                            .target
                                                                            .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                        <FieldError
                                                            message={field(
                                                                'lot_no',
                                                            )}
                                                        />
                                                    </>
                                                ) : (
                                                    <span className="text-muted-foreground">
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
                                                    {line.unit_cost ?? '—'}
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
