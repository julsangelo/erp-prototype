import { Link, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { FieldError, numCell, SelectBox } from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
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
import { show as documentShow } from '@/routes/inventory/documents';
import { show as productionOrderShow } from '@/routes/manufacturing/orders';
import {
    receive,
    returnComponents,
    sendComponents,
    writeOff,
} from '@/routes/purchasing/orders/subcontract';

export type SubcontractComponent = {
    item_id: number;
    label: string;
    unit: string;
    uom_id: number;
    precision: number;
    lot_tracked: boolean;
    serial_tracked: boolean;
    per_order_unit: string;
    required: string;
    sent: string;
    used: string;
    returned: string;
    written_off: string;
    at_subcontractor: string;
    at_subcontractor_raw: string;
    to_send_raw: string;
};

export type SubcontractLine = {
    id: number;
    line_no: number;
    item_label: string;
    unit: string;
    ordered: string;
    received: string;
    scrap: string;
    open: string;
    lot_tracked: boolean;
    has_expiry: boolean;
    qc_hold: boolean;
    production_order: {
        id: number;
        number: string;
        status: string;
        status_label: string;
        source: string | null;
        consume: string | null;
        output_location_id: number;
    } | null;
    components: SubcontractComponent[];
    documents: { id: number; number: string; type: string; date: string }[];
    can: {
        send: boolean;
        return: boolean;
        write_off: boolean;
        receive: boolean;
    };
};

export type SubcontractPanelData = {
    lines: SubcontractLine[];
    locations: { id: number; label: string }[];
    reasonCodes: { id: number; label: string }[];
    today: string;
    /** Fresh on every page load: put into a dialog's form each time it opens, so each submission has its own key. */
    idempotencyKey: string;
    can: { view_production_orders: boolean };
};

type Mode = 'send' | 'return' | 'write_off';

const modeText: Record<
    Mode,
    { button: string; title: string; description: string; submit: string }
> = {
    send: {
        button: 'Send components',
        title: 'Send components to the subcontractor',
        description:
            'Posts a transfer from our warehouse to the subcontractor location. The stock stays ours: it is valued but cannot be picked. Defaults are what the order still needs.',
        submit: 'Send',
    },
    return: {
        button: 'Return components',
        title: 'Return components from the subcontractor',
        description:
            'Posts a transfer back from the subcontractor location to our warehouse. Defaults are what is still at the subcontractor for this order.',
        submit: 'Return',
    },
    write_off: {
        button: 'Write off',
        title: 'Write off components at the subcontractor',
        description:
            'Posts a scrap document at the subcontractor location (Dr the reason account / Cr Inventory). Use it for components the subcontractor lost or spoiled.',
        submit: 'Write off',
    },
};

function trimQty(value: number, precision: number): string {
    if (!Number.isFinite(value) || value <= 0) {
        return '0';
    }

    return String(Number(value.toFixed(Math.max(0, Math.min(4, precision)))));
}

function OperationDialog({
    trigger,
    title,
    description,
    open,
    onOpenChange,
    busy,
    submitLabel,
    destructive,
    onSubmit,
    children,
}: {
    trigger: ReactNode;
    title: string;
    description: string;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    busy: boolean;
    submitLabel: string;
    destructive?: boolean;
    onSubmit: () => void;
    children: ReactNode;
}) {
    return (
        <AlertDialog
            open={open}
            onOpenChange={(next) => {
                if (!busy) {
                    onOpenChange(next);
                }
            }}
        >
            <AlertDialogTrigger asChild>{trigger}</AlertDialogTrigger>
            <AlertDialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-3xl">
                <AlertDialogHeader>
                    <AlertDialogTitle>{title}</AlertDialogTitle>
                    <AlertDialogDescription>
                        {description}
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div className="grid gap-3">{children}</div>
                <AlertDialogFooter>
                    <AlertDialogCancel disabled={busy}>
                        Cancel
                    </AlertDialogCancel>
                    <Button
                        variant={destructive ? 'destructive' : 'default'}
                        disabled={busy}
                        onClick={onSubmit}
                    >
                        {submitLabel}
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}

function ComponentsButton({
    orderId,
    line,
    mode,
    data,
}: {
    orderId: number;
    line: SubcontractLine;
    mode: Mode;
    data: SubcontractPanelData;
}) {
    const [open, setOpen] = useState(false);
    const text = modeText[mode];
    const defaults = () =>
        line.components.map((component) => ({
            item_id: component.item_id,
            uom_id: component.uom_id,
            qty: component.serial_tracked
                ? ''
                : mode === 'send'
                  ? component.to_send_raw
                  : component.at_subcontractor_raw,
            lot_no: '',
        }));
    const form = useForm({
        purchase_order_line_id: line.id,
        date: data.today,
        idempotency_key: data.idempotencyKey,
        reason_code_id: '',
        lines: defaults(),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const target =
        mode === 'send'
            ? sendComponents(orderId)
            : mode === 'return'
              ? returnComponents(orderId)
              : writeOff(orderId);

    return (
        <OperationDialog
            trigger={
                <Button
                    size="sm"
                    variant={mode === 'send' ? 'default' : 'outline'}
                >
                    {text.button}
                </Button>
            }
            title={text.title + ' · line ' + line.line_no}
            description={text.description}
            open={open}
            onOpenChange={(next) => {
                if (next) {
                    // The page props carry a new key after every submission (the redirect reloads them); the
                    // form keeps its state across that reload, so the key is taken again on each open.
                    form.setData((previous) => ({
                        ...previous,
                        lines: defaults(),
                        idempotency_key: data.idempotencyKey,
                    }));
                    form.clearErrors();
                }

                setOpen(next);
            }}
            busy={form.processing}
            submitLabel={text.submit}
            destructive={mode === 'write_off'}
            onSubmit={() =>
                form.submit(target, {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                })
            }
        >
            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Component</TableHead>
                            <TableHead scope="col" className={numCell}>
                                {mode === 'send'
                                    ? 'Still needed'
                                    : 'At subcontractor'}
                            </TableHead>
                            <TableHead scope="col">Qty</TableHead>
                            <TableHead scope="col">Lot</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {line.components.map((component, index) => (
                            <TableRow key={component.item_id}>
                                <TableCell>
                                    <p>{component.label}</p>
                                    {component.serial_tracked && (
                                        <p className="text-xs text-muted-foreground">
                                            Serial-tracked components cannot go
                                            to a subcontractor yet.
                                        </p>
                                    )}
                                    <FieldError
                                        message={
                                            errors[
                                                'lines.' + index + '.item_id'
                                            ]
                                        }
                                    />
                                </TableCell>
                                <TableCell className={numCell}>
                                    {mode === 'send'
                                        ? component.to_send_raw
                                        : component.at_subcontractor}{' '}
                                    {component.unit}
                                </TableCell>
                                <TableCell>
                                    <Input
                                        aria-label={'Qty of ' + component.label}
                                        inputMode="decimal"
                                        className="w-28"
                                        disabled={component.serial_tracked}
                                        value={
                                            form.data.lines[index]?.qty ?? ''
                                        }
                                        onChange={(event) =>
                                            form.setData(
                                                'lines',
                                                form.data.lines.map((row, at) =>
                                                    at === index
                                                        ? {
                                                              ...row,
                                                              qty: event.target
                                                                  .value,
                                                          }
                                                        : row,
                                                ),
                                            )
                                        }
                                        aria-invalid={
                                            errors['lines.' + index + '.qty']
                                                ? true
                                                : undefined
                                        }
                                    />
                                    <FieldError
                                        message={
                                            errors['lines.' + index + '.qty']
                                        }
                                    />
                                </TableCell>
                                <TableCell>
                                    {component.lot_tracked ? (
                                        <Input
                                            aria-label={
                                                'Lot of ' + component.label
                                            }
                                            placeholder="Earliest expiry first"
                                            className="w-40 font-mono"
                                            value={
                                                form.data.lines[index]
                                                    ?.lot_no ?? ''
                                            }
                                            onChange={(event) =>
                                                form.setData(
                                                    'lines',
                                                    form.data.lines.map(
                                                        (row, at) =>
                                                            at === index
                                                                ? {
                                                                      ...row,
                                                                      lot_no: event
                                                                          .target
                                                                          .value,
                                                                  }
                                                                : row,
                                                    ),
                                                )
                                            }
                                        />
                                    ) : (
                                        <span className="text-muted-foreground">
                                            —
                                        </span>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>
            <FieldError message={errors.lines ?? errors.materials} />
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="grid gap-1.5">
                    <Label htmlFor={'sc-date-' + mode + '-' + line.id}>
                        Date
                    </Label>
                    <Input
                        id={'sc-date-' + mode + '-' + line.id}
                        type="date"
                        value={form.data.date}
                        max={data.today}
                        onChange={(event) =>
                            form.setData('date', event.target.value)
                        }
                    />
                    <FieldError message={errors.date} />
                </div>
                {mode === 'write_off' && (
                    <div className="grid gap-1.5">
                        <Label htmlFor={'sc-reason-' + line.id}>
                            Reason code
                        </Label>
                        <SelectBox
                            id={'sc-reason-' + line.id}
                            value={form.data.reason_code_id}
                            onChange={(value) =>
                                form.setData('reason_code_id', value)
                            }
                            options={data.reasonCodes.map((reason) => ({
                                value: String(reason.id),
                                label: reason.label,
                            }))}
                            placeholder="Choose a reason"
                            invalid={Boolean(errors.reason_code_id)}
                        />
                        <FieldError message={errors.reason_code_id} />
                    </div>
                )}
            </div>
            <FieldError
                message={
                    errors.purchase_order_line_id ??
                    errors.order ??
                    errors.idempotency_key
                }
            />
        </OperationDialog>
    );
}

function ReceiveButton({
    orderId,
    line,
    data,
}: {
    orderId: number;
    line: SubcontractLine;
    data: SubcontractPanelData;
}) {
    const [open, setOpen] = useState(false);
    const [edited, setEdited] = useState(false);
    const form = useForm({
        purchase_order_line_id: line.id,
        good_qty: line.open,
        scrap_qty: '0',
        lot_no: '',
        expiry_date: '',
        output_location_id: line.production_order
            ? String(line.production_order.output_location_id)
            : '',
        date: data.today,
        idempotency_key: data.idempotencyKey,
        materials: [] as { item_id: number; qty: string }[],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const units =
        (Number(form.data.good_qty) || 0) + (Number(form.data.scrap_qty) || 0);
    const bomQty = (component: SubcontractComponent) =>
        trimQty(Number(component.per_order_unit) * units, component.precision);
    const materialQty = (component: SubcontractComponent, index: number) =>
        edited
            ? (form.data.materials[index]?.qty ?? bomQty(component))
            : bomQty(component);

    return (
        <OperationDialog
            trigger={<Button size="sm">Receive finished goods</Button>}
            title={'Receive finished goods · line ' + line.line_no}
            description="Uses the components at the subcontractor (Dr WIP / Cr Inventory), books the fee for the good qty (Dr WIP / Cr GRNI) and puts the finished goods into stock at the planned cost (Dr Inventory / Cr WIP). Scrap uses components but carries no fee."
            open={open}
            onOpenChange={(next) => {
                if (next) {
                    // A new key and the line's current open qty for every receipt (see ComponentsButton).
                    setEdited(false);
                    form.setData((previous) => ({
                        ...previous,
                        good_qty: line.open,
                        scrap_qty: '0',
                        materials: [],
                        idempotency_key: data.idempotencyKey,
                    }));
                    form.clearErrors();
                }

                setOpen(next);
            }}
            busy={form.processing}
            submitLabel="Receive"
            onSubmit={() => {
                form.transform((values) => ({
                    ...values,
                    materials: edited
                        ? line.components.map((component, index) => ({
                              item_id: component.item_id,
                              qty: materialQty(component, index),
                          }))
                        : null,
                }));
                form.submit(receive(orderId), {
                    preserveScroll: true,
                    onSuccess: () => setOpen(false),
                });
            }}
        >
            <div className="grid gap-3 sm:grid-cols-2">
                <div className="grid gap-1.5">
                    <Label htmlFor={'sc-good-' + line.id}>
                        Good qty ({line.unit})
                    </Label>
                    <Input
                        id={'sc-good-' + line.id}
                        inputMode="decimal"
                        value={form.data.good_qty}
                        onChange={(event) =>
                            form.setData('good_qty', event.target.value)
                        }
                        aria-invalid={errors.good_qty ? true : undefined}
                    />
                    <FieldError message={errors.good_qty} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor={'sc-scrap-' + line.id}>
                        Scrap at subcontractor ({line.unit})
                    </Label>
                    <Input
                        id={'sc-scrap-' + line.id}
                        inputMode="decimal"
                        value={form.data.scrap_qty}
                        onChange={(event) =>
                            form.setData('scrap_qty', event.target.value)
                        }
                        aria-invalid={errors.scrap_qty ? true : undefined}
                    />
                    <FieldError message={errors.scrap_qty} />
                </div>
                {line.lot_tracked && (
                    <div className="grid gap-1.5">
                        <Label htmlFor={'sc-lot-' + line.id}>Output lot</Label>
                        <Input
                            id={'sc-lot-' + line.id}
                            className="font-mono"
                            placeholder="Numbered from the order when blank"
                            value={form.data.lot_no}
                            onChange={(event) =>
                                form.setData('lot_no', event.target.value)
                            }
                        />
                        <FieldError message={errors.lot_no} />
                    </div>
                )}
                {line.has_expiry && (
                    <div className="grid gap-1.5">
                        <Label htmlFor={'sc-expiry-' + line.id}>
                            Expiry date
                        </Label>
                        <Input
                            id={'sc-expiry-' + line.id}
                            type="date"
                            value={form.data.expiry_date}
                            onChange={(event) =>
                                form.setData('expiry_date', event.target.value)
                            }
                        />
                        <FieldError message={errors.expiry_date} />
                    </div>
                )}
                <div className="grid gap-1.5">
                    <Label htmlFor={'sc-into-' + line.id}>Into</Label>
                    <SelectBox
                        id={'sc-into-' + line.id}
                        value={form.data.output_location_id}
                        onChange={(value) =>
                            form.setData('output_location_id', value)
                        }
                        options={data.locations.map((location) => ({
                            value: String(location.id),
                            label: location.label,
                        }))}
                        invalid={Boolean(errors.output_location_id)}
                    />
                    {line.qc_hold && (
                        <p className="text-xs text-muted-foreground">
                            This item needs QC: the output lot goes on quality
                            hold until it is released.
                        </p>
                    )}
                    <FieldError message={errors.output_location_id} />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor={'sc-rdate-' + line.id}>Receipt date</Label>
                    <Input
                        id={'sc-rdate-' + line.id}
                        type="date"
                        value={form.data.date}
                        max={data.today}
                        onChange={(event) =>
                            form.setData('date', event.target.value)
                        }
                    />
                    <FieldError message={errors.date} />
                </div>
            </div>
            <div className="grid gap-1.5">
                <p className="text-sm font-medium">Components used</p>
                <p className="text-xs text-muted-foreground">
                    BOM × (good + scrap). Change a qty when the subcontractor
                    reports more or less.
                </p>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Component</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    At subcontractor
                                </TableHead>
                                <TableHead scope="col">Used</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {line.components.map((component, index) => (
                                <TableRow key={component.item_id}>
                                    <TableCell>{component.label}</TableCell>
                                    <TableCell className={numCell}>
                                        {component.at_subcontractor}{' '}
                                        {component.unit}
                                    </TableCell>
                                    <TableCell>
                                        <Input
                                            aria-label={
                                                'Used qty of ' + component.label
                                            }
                                            inputMode="decimal"
                                            className="w-28"
                                            value={materialQty(
                                                component,
                                                index,
                                            )}
                                            onChange={(event) => {
                                                const current =
                                                    line.components.map(
                                                        (row, at) => ({
                                                            item_id:
                                                                row.item_id,
                                                            qty: materialQty(
                                                                row,
                                                                at,
                                                            ),
                                                        }),
                                                    );
                                                current[index] = {
                                                    item_id: component.item_id,
                                                    qty: event.target.value,
                                                };
                                                form.setData(
                                                    'materials',
                                                    current,
                                                );
                                                setEdited(true);
                                            }}
                                        />
                                        <FieldError
                                            message={
                                                errors[
                                                    'materials.' +
                                                        index +
                                                        '.qty'
                                                ]
                                            }
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                <FieldError message={errors.materials} />
            </div>
            <FieldError
                message={
                    errors.purchase_order_line_id ??
                    errors.order ??
                    errors.fee_amount ??
                    errors.idempotency_key
                }
            />
        </OperationDialog>
    );
}

/** Subcontract lines of the purchase order page: components, documents and the four operations. */
export default function SubcontractPanel({ orderId }: { orderId: number }) {
    const data = usePage<{ subcontracting?: SubcontractPanelData | null }>()
        .props.subcontracting;

    if (!data) {
        return null;
    }

    return (
        <section aria-labelledby="po-subcontract" className="grid gap-3">
            <h2 id="po-subcontract" className="text-[15px] font-semibold">
                Subcontracting
            </h2>
            {data.lines.map((line) => (
                <div
                    key={line.id}
                    className="grid gap-3 rounded-lg border border-border p-4"
                >
                    <div className="flex flex-wrap items-start justify-between gap-3">
                        <div className="grid gap-1">
                            <p className="font-medium">
                                Line {line.line_no} · {line.item_label}
                            </p>
                            <p className="text-sm text-muted-foreground">
                                {line.received} of {line.ordered} {line.unit}{' '}
                                received · {line.scrap} scrap
                                {line.production_order?.consume
                                    ? ' · components go to ' +
                                      line.production_order.consume
                                    : ''}
                            </p>
                        </div>
                        <div className="flex flex-wrap items-center gap-2">
                            {line.can.return && (
                                <ComponentsButton
                                    orderId={orderId}
                                    line={line}
                                    mode="return"
                                    data={data}
                                />
                            )}
                            {line.can.write_off && (
                                <ComponentsButton
                                    orderId={orderId}
                                    line={line}
                                    mode="write_off"
                                    data={data}
                                />
                            )}
                            {line.can.send && (
                                <ComponentsButton
                                    orderId={orderId}
                                    line={line}
                                    mode="send"
                                    data={data}
                                />
                            )}
                            {line.can.receive && (
                                <ReceiveButton
                                    orderId={orderId}
                                    line={line}
                                    data={data}
                                />
                            )}
                        </div>
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-sm">
                        {line.production_order &&
                        data.can.view_production_orders ? (
                            <Link
                                href={
                                    productionOrderShow(
                                        line.production_order.id,
                                    ).url
                                }
                                className="inline-flex items-center gap-2 rounded-md border border-border px-2.5 py-1 hover:underline"
                            >
                                <span className="font-mono text-xs font-semibold">
                                    {line.production_order.number}
                                </span>
                                <StatusBadge tone="info">
                                    {line.production_order.status_label}
                                </StatusBadge>
                            </Link>
                        ) : line.production_order ? (
                            <span className="inline-flex items-center gap-2 rounded-md border border-border px-2.5 py-1">
                                <span className="font-mono text-xs font-semibold">
                                    {line.production_order.number}
                                </span>
                                <StatusBadge tone="info">
                                    {line.production_order.status_label}
                                </StatusBadge>
                            </span>
                        ) : (
                            <span className="text-muted-foreground">
                                The subcontract production order is created when
                                the purchase order is approved.
                            </span>
                        )}
                        {line.documents.map((document) => (
                            <Link
                                key={document.id}
                                href={documentShow(document.id).url}
                                className="rounded-md border border-border px-2.5 py-1 hover:underline"
                            >
                                <span className="font-mono text-xs font-semibold">
                                    {document.number}
                                </span>{' '}
                                <span className="text-xs text-muted-foreground">
                                    {document.type}
                                </span>
                            </Link>
                        ))}
                    </div>
                    {line.components.length > 0 && (
                        <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        <TableHead scope="col">
                                            Component
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Required
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Sent
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Used
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Returned
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Written off
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            At subcontractor
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {line.components.map((component) => (
                                        <TableRow key={component.item_id}>
                                            <TableCell>
                                                {component.label}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {component.required}{' '}
                                                {component.unit}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {component.sent}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {component.used}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {component.returned}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {component.written_off}
                                            </TableCell>
                                            <TableCell
                                                className={
                                                    numCell + ' font-semibold'
                                                }
                                            >
                                                {component.at_subcontractor}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </div>
            ))}
        </section>
    );
}
