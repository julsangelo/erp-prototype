import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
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
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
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
    create as createOrder,
    show as showOrder,
} from '@/routes/purchasing/orders';
import { create as createRfq } from '@/routes/purchasing/rfqs';
import {
    cancel as cancelRequest,
    index,
    store,
    submit as submitRequest,
    update,
} from '@/routes/purchasing/requests';
import FieldError from '../field-error';
import { fieldStyle, formatDate, pesoExact } from '../format';
import { requestTone } from './tone';

type ItemOption = {
    id: number;
    sku: string;
    name: string;
    base_uom_id: number;
    uoms: { id: number; symbol: string }[];
};

type Line = {
    id: number;
    item_id: number;
    item_label: string;
    qty: string;
    uom_id: number;
    uom_symbol: string;
    needed_by: string | null;
    est_unit_cost: string | null;
    amount: string | null;
    source_type: string | null;
    source_id: number | null;
    notes: string | null;
    orders: { id: number; number: string }[];
};

type PurchaseRequest = {
    id: number;
    number: string;
    status: string;
    status_label: string;
    source: string;
    source_label: string;
    department_id: number | null;
    department: string | null;
    needed_by: string | null;
    notes: string | null;
    requested_by: string | null;
    approved_by: string | null;
    approved_at: string | null;
    rejection_comment: string | null;
    /** Null without purchasing.prices.view. */
    est_total: string | null;
    orders: { id: number; number: string }[];
    lines: Line[];
};

type Step = {
    step: number;
    role_name: string | null;
    approver_name: string | null;
    status: string;
    status_label: string;
    acted_at: string | null;
    comment: string | null;
};

type Can = {
    view_prices: boolean;
    update: boolean;
    submit: boolean;
    cancel: boolean;
    create_po: boolean;
    request_quotes: boolean;
};

type LineForm = {
    id: number | null;
    item_id: string;
    qty: string;
    uom_id: string;
    needed_by: string;
    est_unit_cost: string;
    notes: string;
};

type FormData = {
    department_id: string;
    needed_by: string;
    notes: string;
    lines: LineForm[];
};

const NONE = 'none';

const stepTone: Record<string, 'success' | 'danger' | 'warning' | 'muted'> = {
    approved: 'success',
    rejected: 'danger',
    waiting: 'warning',
    pending: 'muted',
    skipped: 'muted',
};

const textarea =
    'min-h-20 w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-none outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-muted/50';

const selectStyle = 'w-full data-[size=default]:h-10 ' + fieldStyle;

function blankLine(): LineForm {
    return {
        id: null,
        item_id: '',
        qty: '',
        uom_id: '',
        needed_by: '',
        est_unit_cost: '',
        notes: '',
    };
}

function blankToNull(value: string): string | null {
    return value.trim() === '' ? null : value.trim();
}

export default function RequestShow({
    request,
    options,
    steps,
    can,
}: {
    request: PurchaseRequest | null;
    options: {
        items: ItemOption[];
        departments: { id: number; name: string }[];
        default_department_id?: number | null;
    };
    steps: Step[];
    can: Can;
}) {
    const form = useForm<FormData>({
        department_id:
            request === null
                ? options.default_department_id
                    ? String(options.default_department_id)
                    : NONE
                : request.department_id === null
                  ? NONE
                  : String(request.department_id),
        needed_by: request?.needed_by ?? '',
        notes: request?.notes ?? '',
        lines:
            request && request.lines.length > 0
                ? request.lines.map((line) => ({
                      id: line.id,
                      item_id: String(line.item_id),
                      qty: line.qty,
                      uom_id: String(line.uom_id),
                      needed_by: line.needed_by ?? '',
                      est_unit_cost: line.est_unit_cost ?? '',
                      notes: line.notes ?? '',
                  }))
                : [blankLine()],
    });
    const actions = useForm({});
    const [confirming, setConfirming] = useState(false);
    const [picked, setPicked] = useState<number[] | null>(null);
    const errors = form.errors as Record<string, string | undefined>;
    const title = request ? request.number : 'New purchase request';

    function setLine(position: number, change: Partial<LineForm>) {
        form.setData(
            'lines',
            form.data.lines.map((line, at) =>
                at === position ? { ...line, ...change } : line,
            ),
        );
        form.clearErrors();
    }

    function pickItem(position: number, itemId: string) {
        const item = options.items.find((row) => String(row.id) === itemId);
        setLine(position, {
            item_id: itemId,
            uom_id: item ? String(item.base_uom_id) : '',
        });
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            department_id:
                data.department_id === NONE ? null : data.department_id,
            needed_by: blankToNull(data.needed_by),
            notes: blankToNull(data.notes),
            lines: data.lines.map((line) => ({
                ...(line.id === null ? {} : { id: line.id }),
                item_id: line.item_id === '' ? null : Number(line.item_id),
                qty: blankToNull(line.qty),
                uom_id: line.uom_id === '' ? null : Number(line.uom_id),
                needed_by: blankToNull(line.needed_by),
                est_unit_cost: blankToNull(line.est_unit_cost),
                notes: blankToNull(line.notes),
            })),
        }));
        form.submit(request ? update(request.id) : store(), {
            preserveScroll: true,
            onSuccess: () => form.setDefaults(),
        });
    }

    const draftTotal = form.data.lines.reduce(
        (sum, line) =>
            sum + Number(line.qty || 0) * Number(line.est_unit_cost || 0),
        0,
    );
    const openLines =
        request?.lines.filter((line) => line.orders.length === 0) ?? [];
    const selectedLines = (picked ?? openLines.map((line) => line.id)).filter(
        (id) => openLines.some((line) => line.id === id),
    );
    const purchaseOrderUrl =
        request === null
            ? '#'
            : createOrder({
                  query: {
                      request: request.id,
                      ...(selectedLines.length === openLines.length
                          ? {}
                          : { lines: selectedLines.join(',') }),
                  },
              }).url;

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase requests', href: index().url },
                { label: title },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            {title}
                        </h1>
                        {request && (
                            <StatusBadge
                                tone={requestTone[request.status] ?? 'muted'}
                            >
                                {request.status_label}
                            </StatusBadge>
                        )}
                    </div>
                    {request && (
                        <p className="text-sm text-muted-foreground">
                            {request.source_label}
                            {request.requested_by
                                ? ' · raised by ' + request.requested_by
                                : ''}
                            {request.department
                                ? ' · ' + request.department
                                : ''}
                            {request.needed_by
                                ? ' · needed by ' +
                                  formatDate(request.needed_by)
                                : ''}
                            {request.approved_by
                                ? ' · approved by ' + request.approved_by
                                : ''}
                        </p>
                    )}
                </div>
                {request && (
                    <div className="flex flex-wrap gap-2">
                        {can.cancel && (
                            <AlertDialog
                                open={confirming}
                                onOpenChange={(open) => {
                                    if (!actions.processing) {
                                        setConfirming(open);
                                    }
                                }}
                            >
                                <AlertDialogTrigger asChild>
                                    <Button variant="outline" size="sm">
                                        Cancel request
                                    </Button>
                                </AlertDialogTrigger>
                                <AlertDialogContent size="sm">
                                    <AlertDialogHeader>
                                        <AlertDialogTitle>
                                            Cancel {request.number}?
                                        </AlertDialogTitle>
                                        <AlertDialogDescription>
                                            The request stays on record as
                                            cancelled and any open approval is
                                            closed.
                                        </AlertDialogDescription>
                                    </AlertDialogHeader>
                                    <AlertDialogFooter>
                                        <AlertDialogCancel
                                            disabled={actions.processing}
                                        >
                                            Keep request
                                        </AlertDialogCancel>
                                        <Button
                                            disabled={actions.processing}
                                            onClick={() =>
                                                actions.submit(
                                                    cancelRequest(request.id),
                                                    {
                                                        preserveScroll: true,
                                                        onSuccess: () =>
                                                            setConfirming(
                                                                false,
                                                            ),
                                                    },
                                                )
                                            }
                                        >
                                            Cancel request
                                        </Button>
                                    </AlertDialogFooter>
                                </AlertDialogContent>
                            </AlertDialog>
                        )}
                        {can.submit && (
                            <Button
                                size="sm"
                                disabled={
                                    actions.processing ||
                                    form.isDirty ||
                                    form.processing
                                }
                                title={
                                    form.isDirty
                                        ? 'Save your changes first'
                                        : undefined
                                }
                                onClick={() =>
                                    actions.submit(submitRequest(request.id), {
                                        preserveScroll: true,
                                    })
                                }
                            >
                                Submit for approval
                            </Button>
                        )}
                        {can.request_quotes && request && (
                            <Button asChild size="sm" variant="outline">
                                <Link
                                    href={
                                        createRfq({
                                            query: { request: request.id },
                                        }).url
                                    }
                                >
                                    Request quotations
                                </Link>
                            </Button>
                        )}
                        {can.create_po &&
                            (selectedLines.length > 0 ? (
                                <Button asChild size="sm">
                                    <a href={purchaseOrderUrl}>
                                        Create PO from selected
                                    </a>
                                </Button>
                            ) : (
                                <Button size="sm" disabled>
                                    Create PO from selected
                                </Button>
                            ))}
                    </div>
                )}
            </div>

            {request?.rejection_comment && request.status === 'draft' && (
                <div
                    role="alert"
                    className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                >
                    <p className="font-medium">Sent back by an approver</p>
                    <p>{request.rejection_comment}</p>
                </div>
            )}

            {request && request.orders.length > 0 && (
                <section
                    aria-label="Document chain"
                    className="flex flex-wrap items-center gap-2 text-sm"
                >
                    <div className="grid rounded-md border border-primary px-3 py-1.5">
                        <span className="font-medium tabular-nums">
                            {request.number}
                        </span>
                        <span className="text-xs text-muted-foreground">
                            {request.status_label.toLowerCase()}
                        </span>
                    </div>
                    <span aria-hidden="true" className="text-muted-foreground">
                        →
                    </span>
                    {request.orders.map((order) => (
                        <Link
                            key={order.id}
                            href={showOrder(order.id)}
                            className="rounded-md border border-border px-3 py-1.5 font-medium tabular-nums hover:underline"
                        >
                            {order.number}
                        </Link>
                    ))}
                </section>
            )}

            {errors.document && (
                <p role="alert" className="text-sm text-destructive">
                    {errors.document}
                </p>
            )}

            {can.update ? (
                <form onSubmit={save} noValidate className="grid gap-6">
                    <section className="grid gap-4 rounded-lg border border-border p-4 sm:grid-cols-3">
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="department_id">Department</Label>
                            <Select
                                value={form.data.department_id}
                                onValueChange={(value) =>
                                    form.setData('department_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="department_id"
                                    className={selectStyle}
                                >
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent position="popper">
                                    <SelectItem value={NONE}>
                                        No department
                                    </SelectItem>
                                    {request?.department_id &&
                                        request.department &&
                                        !options.departments.some(
                                            ({ id }) =>
                                                id === request.department_id,
                                        ) && (
                                            <SelectItem
                                                value={String(
                                                    request.department_id,
                                                )}
                                                disabled
                                            >
                                                {request.department} (inactive)
                                            </SelectItem>
                                        )}
                                    {options.departments.map((department) => (
                                        <SelectItem
                                            key={department.id}
                                            value={String(department.id)}
                                        >
                                            {department.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <FieldError
                                id="department-error"
                                message={errors.department_id}
                            />
                        </div>
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="needed_by">Needed by</Label>
                            <Input
                                id="needed_by"
                                type="date"
                                value={form.data.needed_by}
                                className={fieldStyle}
                                aria-invalid={Boolean(errors.needed_by)}
                                onChange={(event) =>
                                    form.setData(
                                        'needed_by',
                                        event.target.value,
                                    )
                                }
                            />
                            <FieldError
                                id="needed-by-error"
                                message={errors.needed_by}
                            />
                        </div>
                        <div className="grid content-start gap-1.5 sm:col-span-3">
                            <Label htmlFor="notes">Notes</Label>
                            <textarea
                                id="notes"
                                value={form.data.notes}
                                maxLength={2000}
                                className={textarea}
                                onChange={(event) =>
                                    form.setData('notes', event.target.value)
                                }
                            />
                            <FieldError
                                id="notes-error"
                                message={errors.notes}
                            />
                        </div>
                    </section>

                    <section aria-labelledby="lines" className="grid gap-3">
                        <div className="flex items-center justify-between gap-3">
                            <h2
                                id="lines"
                                className="text-[15px] font-semibold"
                            >
                                Lines
                            </h2>
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    form.setData('lines', [
                                        ...form.data.lines,
                                        blankLine(),
                                    ])
                                }
                            >
                                Add line
                            </Button>
                        </div>
                        <FieldError id="lines-error" message={errors.lines} />
                        <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        <TableHead scope="col">Item</TableHead>
                                        <TableHead scope="col">
                                            Quantity
                                        </TableHead>
                                        <TableHead scope="col">Unit</TableHead>
                                        <TableHead scope="col">
                                            Est. cost (₱)
                                        </TableHead>
                                        <TableHead scope="col">
                                            Needed by
                                        </TableHead>
                                        <TableHead scope="col">
                                            <span className="sr-only">
                                                Remove
                                            </span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {form.data.lines.map((line, position) => (
                                        <LineRow
                                            key={position}
                                            position={position}
                                            line={line}
                                            items={options.items}
                                            errors={errors}
                                            canRemove={
                                                form.data.lines.length > 1
                                            }
                                            onItem={pickItem}
                                            onChange={setLine}
                                            onRemove={(at) =>
                                                form.setData(
                                                    'lines',
                                                    form.data.lines.filter(
                                                        (_, index) =>
                                                            index !== at,
                                                    ),
                                                )
                                            }
                                        />
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                        {can.view_prices && (
                            <p className="text-right text-sm">
                                <span className="text-muted-foreground">
                                    Estimated value{' '}
                                </span>
                                <span className="font-medium tabular-nums">
                                    {pesoExact(draftTotal)}
                                </span>
                            </p>
                        )}
                    </section>

                    <div className="flex gap-2">
                        <Button type="submit" disabled={form.processing}>
                            {request ? 'Save draft' : 'Create draft'}
                        </Button>
                        <Button asChild variant="outline">
                            <Link href={index()}>Back to requests</Link>
                        </Button>
                    </div>
                </form>
            ) : (
                request && (
                    <section aria-labelledby="lines" className="grid gap-3">
                        <h2 id="lines" className="text-[15px] font-semibold">
                            Lines
                        </h2>
                        <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        {can.create_po && (
                                            <TableHead scope="col">
                                                <span className="sr-only">
                                                    Select
                                                </span>
                                            </TableHead>
                                        )}
                                        <TableHead scope="col">Item</TableHead>
                                        <TableHead
                                            scope="col"
                                            className="text-right"
                                        >
                                            Requested
                                        </TableHead>
                                        {can.view_prices && (
                                            <>
                                                <TableHead
                                                    scope="col"
                                                    className="text-right"
                                                >
                                                    Est. cost (₱)
                                                </TableHead>
                                                <TableHead
                                                    scope="col"
                                                    className="text-right"
                                                >
                                                    Amount (₱)
                                                </TableHead>
                                            </>
                                        )}
                                        <TableHead scope="col">
                                            Needed by
                                        </TableHead>
                                        <TableHead scope="col">
                                            Source
                                        </TableHead>
                                        <TableHead scope="col">
                                            Purchase order
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {request.lines.map((line) => (
                                        <TableRow key={line.id}>
                                            {can.create_po && (
                                                <TableCell className="w-10">
                                                    <input
                                                        type="checkbox"
                                                        aria-label={
                                                            'Select ' +
                                                            line.item_label
                                                        }
                                                        checked={selectedLines.includes(
                                                            line.id,
                                                        )}
                                                        disabled={
                                                            line.orders.length >
                                                            0
                                                        }
                                                        onChange={(event) =>
                                                            setPicked(
                                                                event.target
                                                                    .checked
                                                                    ? [
                                                                          ...selectedLines,
                                                                          line.id,
                                                                      ]
                                                                    : selectedLines.filter(
                                                                          (
                                                                              id,
                                                                          ) =>
                                                                              id !==
                                                                              line.id,
                                                                      ),
                                                            )
                                                        }
                                                    />
                                                </TableCell>
                                            )}
                                            <TableCell>
                                                {line.item_label}
                                                {line.notes && (
                                                    <p className="text-xs text-muted-foreground">
                                                        {line.notes}
                                                    </p>
                                                )}
                                            </TableCell>
                                            <TableCell className="text-right tabular-nums">
                                                {line.qty} {line.uom_symbol}
                                            </TableCell>
                                            {can.view_prices && (
                                                <>
                                                    <TableCell className="text-right tabular-nums">
                                                        {line.est_unit_cost ??
                                                            '—'}
                                                    </TableCell>
                                                    <TableCell className="text-right tabular-nums">
                                                        {line.amount === null
                                                            ? '—'
                                                            : pesoExact(
                                                                  line.amount,
                                                              )}
                                                    </TableCell>
                                                </>
                                            )}
                                            <TableCell>
                                                {formatDate(line.needed_by)}
                                            </TableCell>
                                            <TableCell className="text-muted-foreground">
                                                {line.source_type
                                                    ? line.source_type +
                                                      (line.source_id
                                                          ? ' #' +
                                                            line.source_id
                                                          : '')
                                                    : '—'}
                                            </TableCell>
                                            <TableCell>
                                                <OrderLinks
                                                    orders={line.orders}
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                </TableBody>
                            </Table>
                        </div>
                        <p className="text-right text-sm">
                            <span className="text-muted-foreground">
                                Estimated value{' '}
                            </span>
                            <span className="font-medium tabular-nums">
                                {request.est_total === null
                                    ? '—'
                                    : pesoExact(request.est_total)}
                            </span>
                        </p>
                        {request.notes && (
                            <p className="text-sm whitespace-pre-line text-muted-foreground">
                                {request.notes}
                            </p>
                        )}
                    </section>
                )
            )}

            {steps.length > 0 && (
                <section
                    aria-labelledby="approval"
                    className="grid gap-3 rounded-lg border border-border p-4"
                >
                    <h2 id="approval" className="text-[15px] font-semibold">
                        Approval
                    </h2>
                    <ol className="grid gap-2 text-sm">
                        {steps.map((step, position) => (
                            <li
                                key={position}
                                className="flex flex-wrap items-center gap-2"
                            >
                                <span className="text-muted-foreground">
                                    Step {step.step}
                                </span>
                                <span>{step.role_name ?? 'Any approver'}</span>
                                <StatusBadge
                                    tone={stepTone[step.status] ?? 'muted'}
                                >
                                    {step.status_label}
                                </StatusBadge>
                                {step.approver_name && (
                                    <span className="text-muted-foreground">
                                        {step.approver_name}
                                        {step.acted_at
                                            ? ' · ' + formatDate(step.acted_at)
                                            : ''}
                                    </span>
                                )}
                                {step.comment && (
                                    <span className="text-muted-foreground">
                                        “{step.comment}”
                                    </span>
                                )}
                            </li>
                        ))}
                    </ol>
                </section>
            )}
        </AppLayout>
    );
}

function LineRow({
    position,
    line,
    items,
    errors,
    canRemove,
    onItem,
    onChange,
    onRemove,
}: {
    position: number;
    line: LineForm;
    items: ItemOption[];
    errors: Record<string, string | undefined>;
    canRemove: boolean;
    onItem: (position: number, itemId: string) => void;
    onChange: (position: number, change: Partial<LineForm>) => void;
    onRemove: (position: number) => void;
}) {
    const item = items.find((row) => String(row.id) === line.item_id);
    const prefix = 'lines.' + position + '.';
    const label = (name: string) => name + ', line ' + (position + 1);

    return (
        <TableRow className="align-top">
            <TableCell className="min-w-64">
                <Select
                    value={line.item_id}
                    onValueChange={(value) => onItem(position, value)}
                >
                    <SelectTrigger
                        aria-label={label('Item')}
                        className={selectStyle}
                        aria-invalid={Boolean(errors[prefix + 'item_id'])}
                    >
                        <SelectValue placeholder="Select item" />
                    </SelectTrigger>
                    <SelectContent position="popper">
                        {items.map((row) => (
                            <SelectItem key={row.id} value={String(row.id)}>
                                {row.sku} {row.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldError
                    id={prefix + 'item_id-error'}
                    message={errors[prefix + 'item_id']}
                />
            </TableCell>
            <TableCell className="w-32">
                <Input
                    aria-label={label('Quantity')}
                    inputMode="decimal"
                    value={line.qty}
                    className={fieldStyle}
                    aria-invalid={Boolean(errors[prefix + 'qty'])}
                    onChange={(event) =>
                        onChange(position, { qty: event.target.value })
                    }
                />
                <FieldError
                    id={prefix + 'qty-error'}
                    message={errors[prefix + 'qty']}
                />
            </TableCell>
            <TableCell className="w-28">
                <Select
                    value={line.uom_id}
                    disabled={!item}
                    onValueChange={(value) =>
                        onChange(position, { uom_id: value })
                    }
                >
                    <SelectTrigger
                        aria-label={label('Unit')}
                        className={selectStyle}
                        aria-invalid={Boolean(errors[prefix + 'uom_id'])}
                    >
                        <SelectValue placeholder="Unit" />
                    </SelectTrigger>
                    <SelectContent position="popper">
                        {(item?.uoms ?? []).map((uom) => (
                            <SelectItem key={uom.id} value={String(uom.id)}>
                                {uom.symbol}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldError
                    id={prefix + 'uom_id-error'}
                    message={errors[prefix + 'uom_id']}
                />
            </TableCell>
            <TableCell className="w-36">
                <Input
                    aria-label={label('Estimated cost')}
                    inputMode="decimal"
                    value={line.est_unit_cost}
                    className={fieldStyle}
                    aria-invalid={Boolean(errors[prefix + 'est_unit_cost'])}
                    onChange={(event) =>
                        onChange(position, {
                            est_unit_cost: event.target.value,
                        })
                    }
                />
                <FieldError
                    id={prefix + 'est_unit_cost-error'}
                    message={errors[prefix + 'est_unit_cost']}
                />
            </TableCell>
            <TableCell className="w-44">
                <Input
                    aria-label={label('Needed by')}
                    type="date"
                    value={line.needed_by}
                    className={fieldStyle}
                    onChange={(event) =>
                        onChange(position, { needed_by: event.target.value })
                    }
                />
            </TableCell>
            <TableCell className="w-20">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    disabled={!canRemove}
                    onClick={() => onRemove(position)}
                >
                    Remove
                </Button>
            </TableCell>
        </TableRow>
    );
}

function OrderLinks({ orders }: { orders: { id: number; number: string }[] }) {
    if (orders.length === 0) {
        return <span className="text-muted-foreground">—</span>;
    }

    return (
        <span className="flex flex-wrap gap-x-2">
            {orders.map((order) => (
                <Link
                    key={order.id}
                    href={showOrder(order.id)}
                    className="font-medium tabular-nums hover:underline"
                >
                    {order.number}
                </Link>
            ))}
        </span>
    );
}
