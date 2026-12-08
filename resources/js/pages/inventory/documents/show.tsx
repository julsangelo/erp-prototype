import { Link, router, useForm, usePage } from '@inertiajs/react';
import type { ReactNode, SubmitEvent } from 'react';
import {
    ConfirmButton,
    FieldError,
    fieldStyle,
    invalidLabel,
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
    documentStatusLabels,
    documentStatusTones,
    money,
    previewBase,
    qty,
    rawNumber,
} from '@/lib/inventory-format';
import { useCan, useFeature } from '@/lib/permissions';
import {
    approve,
    cancel,
    index,
    post,
    receive,
    reverse,
    show,
    store,
    submit as submitDocument,
    update,
} from '@/routes/inventory/documents';
import type { DocumentItemOption, DocumentShow } from '@/types/inventory';

type LineForm = {
    id: string;
    item_id: string;
    qty: string;
    uom_id: string;
    /** Adjustments only: stock gained enters, stock lost leaves. */
    direction: 'gain' | 'loss';
    /** Adjustments only: where the gain lands or the loss leaves. */
    location_id: string;
    lot_id: string;
    lot_no: string;
    expiry_date: string;
    serial_no: string;
    unit_cost: string;
};

type DocumentForm = {
    doc_type: string;
    posting_date: string;
    reference: string;
    partner_name: string;
    reason_code_id: string;
    from_location_id: string;
    to_location_id: string;
    lines: LineForm[];
};

const emptyLine: LineForm = {
    id: '',
    item_id: '',
    qty: '',
    uom_id: '',
    direction: 'gain',
    location_id: '',
    lot_id: '',
    lot_no: '',
    expiry_date: '',
    serial_no: '',
    unit_cost: '',
};

const partyLabels: Record<string, string> = {
    receipt: 'Supplier',
    delivery: 'Customer',
    vendor_return: 'Supplier',
    dropship: 'Customer',
};

// Receipt and opening-balance lines may leave the unit cost blank: posting then
// uses the item's standard cost, else its current average.
const optionalCostTypes = ['receipt', 'opening_balance'];

// Types where the header carries the stock locations (adjustments pick one per line).
// Vendor returns are created by Purchasing; Inventory can still edit and post the draft.
const headerFrom = ['delivery', 'scrap', 'transfer', 'vendor_return'];
const headerTo = ['receipt', 'transfer'];

// Whether stock leaves the line's location (so a lot is picked, not typed).
function leavesStock(type: string, line: LineForm) {
    return type === 'adjustment'
        ? line.direction === 'loss'
        : ['delivery', 'scrap', 'transfer', 'vendor_return'].includes(type);
}

// Lines on which a unit cost can be entered (stock entering from outside, or the
// original receipt cost a vendor return is credited at).
function takesCost(type: string, line: LineForm) {
    return (
        optionalCostTypes.includes(type) ||
        type === 'vendor_return' ||
        type === 'dropship' ||
        (type === 'adjustment' && line.direction === 'gain')
    );
}

function today() {
    return new Date().toISOString().slice(0, 10);
}

export default function DocumentShowPage({
    document,
    type,
    types,
    options,
    journalPreview,
    checks,
    activity,
    can,
    idempotencyKey,
    frozenUntil,
}: DocumentShow) {
    const hasFeature = useFeature();
    const hasPermission = useCan();
    const costsVisible = hasPermission('inventory.costs.view');
    const lotsOn = hasFeature('lots');
    const expiryOn = hasFeature('expiry');
    const editable = can.update && (!document || document.status === 'draft');

    const form = useForm<DocumentForm>({
        doc_type: document?.doc_type ?? type ?? types[0]?.value ?? 'receipt',
        posting_date: document?.posting_date ?? today(),
        reference: document?.reference ?? '',
        partner_name: document?.partner_name ?? '',
        reason_code_id: document?.reason_code_id
            ? String(document.reason_code_id)
            : '',
        from_location_id: document?.from_location_id
            ? String(document.from_location_id)
            : '',
        to_location_id: document?.to_location_id
            ? String(document.to_location_id)
            : '',
        lines: document?.lines.length
            ? document.lines.map((line) => {
                  const direction = line.direction ?? 'gain';
                  const location =
                      direction === 'loss'
                          ? line.from_location_id
                          : line.to_location_id;

                  return {
                      id: line.id ? String(line.id) : '',
                      item_id: String(line.item_id),
                      qty: rawNumber(line.qty),
                      uom_id: String(line.uom_id),
                      direction,
                      location_id: location ? String(location) : '',
                      lot_id: line.lot_id ? String(line.lot_id) : '',
                      lot_no: line.lot_no ?? '',
                      expiry_date: line.expiry_date ?? '',
                      serial_no: line.serial_no ?? '',
                      unit_cost: rawNumber(line.unit_cost),
                  };
              })
            : [{ ...emptyLine }],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const data = form.data;
    const typeInfo = types.find((entry) => entry.value === data.doc_type);
    const showCost =
        costsVisible &&
        (optionalCostTypes.includes(data.doc_type) ||
            data.doc_type === 'adjustment' ||
            data.doc_type === 'vendor_return' ||
            data.doc_type === 'dropship');
    const serialsOn = hasFeature('serials');
    const isAdjustment = data.doc_type === 'adjustment';
    const pageErrors = usePage().props.errors as Record<string, string>;
    const actionErrors = Object.entries(pageErrors).filter(
        ([key]) =>
            key === 'document' ||
            key === 'idempotency_key' ||
            (Object.keys(errors).length === 0 &&
                (key === 'posting_date' || key.startsWith('lines'))),
    );
    const itemById = new Map(
        options.items.map((item) => [String(item.id), item]),
    );
    const locationOptions = options.locations.map((location) => ({
        value: String(location.id),
        label: location.label,
    }));
    const steps = [
        'Draft',
        ...(typeInfo?.needs_approval || document?.status === 'for_approval'
            ? ['For approval']
            : document?.status === 'in_transit'
              ? ['In transit']
              : []),
        'Posted',
    ];
    const stepIndex = document
        ? Math.max(
              0,
              steps.indexOf(documentStatusLabels[document.status] ?? 'Draft'),
          )
        : 0;

    function set<K extends keyof DocumentForm>(key: K, value: DocumentForm[K]) {
        form.setData((previous) => ({ ...previous, [key]: value }));
        form.clearErrors(key);
    }

    function setLine(position: number, patch: Partial<LineForm>) {
        form.setData(
            'lines',
            data.lines.map((line, at) =>
                at === position ? { ...line, ...patch } : line,
            ),
        );
        form.clearErrors();
    }

    function pickItem(position: number, value: string) {
        const item = itemById.get(value);

        setLine(position, {
            item_id: value,
            uom_id: item ? String(item.base_uom_id) : '',
            lot_id: '',
            lot_no: '',
            expiry_date: '',
            serial_no: '',
        });
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((values) => ({
            ...values,
            reason_code_id: values.reason_code_id || null,
            from_location_id: values.from_location_id || null,
            to_location_id: values.to_location_id || null,
            reference: values.reference || null,
            partner_name: values.partner_name || null,
            lines: values.lines.map((line) => {
                const adjusting = values.doc_type === 'adjustment';
                const loss = line.direction === 'loss';
                const outbound = leavesStock(values.doc_type, line);
                const tracked = itemById.get(line.item_id)?.tracking;

                return {
                    id: line.id ? Number(line.id) : null,
                    item_id: line.item_id,
                    qty: line.qty,
                    uom_id: line.uom_id,
                    direction: adjusting ? line.direction : null,
                    from_location_id:
                        adjusting && loss ? line.location_id || null : null,
                    to_location_id:
                        adjusting && !loss ? line.location_id || null : null,
                    lot_id:
                        outbound && tracked === 'lot'
                            ? line.lot_id || null
                            : null,
                    lot_no:
                        !outbound && tracked === 'lot'
                            ? line.lot_no || null
                            : null,
                    expiry_date: !outbound ? line.expiry_date || null : null,
                    serial_no:
                        tracked === 'serial' ? line.serial_no || null : null,
                    // Blank costs are fine; clerks (no cost permission) always send null.
                    unit_cost:
                        costsVisible && takesCost(values.doc_type, line)
                            ? line.unit_cost || null
                            : null,
                };
            }),
        }));
        form.submit(document ? update(document.id) : store(), {
            preserveScroll: true,
        });
    }

    function act(route: { url: string; method: 'post' }, withKey = false) {
        router.post(route, withKey ? { idempotency_key: idempotencyKey } : {});
    }

    const typeLabel = typeInfo?.label ?? 'Stock document';
    const columns =
        6 +
        (isAdjustment ? 2 : 0) +
        (serialsOn ? 1 : 0) +
        (lotsOn ? 1 : 0) +
        (lotsOn && expiryOn ? 1 : 0) +
        (showCost ? 1 : 0);

    return (
        <AppLayout
            title={
                document ? document.number : 'New ' + typeLabel.toLowerCase()
            }
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Stock documents', href: index().url },
                { label: document ? document.number : 'New document' },
            ]}
        >
            <form onSubmit={save} noValidate className="grid max-w-6xl gap-6">
                <PageHeader
                    title={
                        document
                            ? document.number
                            : 'New ' + typeLabel.toLowerCase()
                    }
                    subtitle={
                        document ? (
                            <>
                                Created by {document.created_by_name},{' '}
                                {document.created_at}
                                {document.status === 'draft' &&
                                    ' · drafts change no stock'}
                            </>
                        ) : (
                            'Drafts change no stock until posted.'
                        )
                    }
                    actions={
                        <>
                            {document && (
                                <StatusBadge
                                    tone={
                                        documentStatusTones[document.status] ??
                                        'muted'
                                    }
                                    className="self-center"
                                >
                                    {documentStatusLabels[document.status] ??
                                        document.status}
                                </StatusBadge>
                            )}
                            {editable && (
                                <Button
                                    type="submit"
                                    size="sm"
                                    variant="outline"
                                    disabled={form.processing}
                                >
                                    {form.processing ? 'Saving…' : 'Save draft'}
                                </Button>
                            )}
                            {document && can.submit && (
                                <ConfirmButton
                                    label="Submit for approval"
                                    title="Submit for approval?"
                                    description="The document is locked and sent to an approver. You cannot approve your own document."
                                    onConfirm={() =>
                                        act(submitDocument(document.id))
                                    }
                                />
                            )}
                            {document && can.approve && (
                                <ConfirmButton
                                    label="Approve and post"
                                    title="Approve and post this document?"
                                    description="Stock and the journal entry are posted immediately. Posted documents can only be corrected by a reversal."
                                    onConfirm={() =>
                                        act(approve(document.id), true)
                                    }
                                />
                            )}
                            {document && can.post && (
                                <ConfirmButton
                                    label="Post"
                                    title="Post this document?"
                                    description="Stock moves and the journal entry are created. Posted documents are read-only; correct them with a reversal."
                                    onConfirm={() =>
                                        act(post(document.id), true)
                                    }
                                />
                            )}
                            {document && can.receive && (
                                <ConfirmButton
                                    label="Receive"
                                    title="Receive this transfer?"
                                    description="Stock moves from transit into the destination location."
                                    onConfirm={() =>
                                        act(receive(document.id), true)
                                    }
                                />
                            )}
                            {document && can.reverse && (
                                <ConfirmButton
                                    label="Reverse"
                                    variant="outline"
                                    title="Reverse this document?"
                                    description="A new posted document is created that moves the stock back at the original cost. The original stays unchanged."
                                    onConfirm={() =>
                                        act(reverse(document.id), true)
                                    }
                                />
                            )}
                            {document && can.cancel && (
                                <ConfirmButton
                                    label="Cancel document"
                                    variant="destructive"
                                    title="Cancel this document?"
                                    description="The document is marked cancelled and cannot be posted. No stock changes."
                                    onConfirm={() => act(cancel(document.id))}
                                />
                            )}
                        </>
                    }
                />

                {document && (document.reversal_of || document.reversed_by) && (
                    <p
                        role="status"
                        className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {document.reversal_of && (
                            <>
                                This document reverses{' '}
                                <Link
                                    href={show(document.reversal_of.id).url}
                                    className="font-mono underline"
                                >
                                    {document.reversal_of.number}
                                </Link>
                                .{' '}
                            </>
                        )}
                        {document.reversed_by && (
                            <>
                                This document was reversed by{' '}
                                <Link
                                    href={show(document.reversed_by.id).url}
                                    className="font-mono underline"
                                >
                                    {document.reversed_by.number}
                                </Link>
                                .
                            </>
                        )}
                    </p>
                )}

                {actionErrors.length > 0 && (
                    <div
                        role="alert"
                        className="rounded-md border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
                    >
                        <ul className="grid gap-1">
                            {actionErrors.map(([key, message]) => (
                                <li key={key}>{message}</li>
                            ))}
                        </ul>
                    </div>
                )}

                <section aria-label="Document type" className="grid gap-3">
                    <div
                        role="radiogroup"
                        aria-label="Document type"
                        className="flex flex-wrap gap-2"
                    >
                        {types.map((entry) => {
                            const selected = entry.value === data.doc_type;

                            return (
                                <button
                                    key={entry.value}
                                    type="button"
                                    role="radio"
                                    aria-checked={selected}
                                    disabled={Boolean(document) || !editable}
                                    onClick={() => set('doc_type', entry.value)}
                                    className={
                                        'rounded-md border px-3 py-1.5 text-sm focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none disabled:cursor-not-allowed ' +
                                        (selected
                                            ? 'border-primary bg-primary text-primary-foreground'
                                            : 'border-border hover:bg-muted/50 disabled:opacity-50')
                                    }
                                >
                                    {entry.label}
                                </button>
                            );
                        })}
                    </div>
                    <ol
                        aria-label="Status"
                        className="flex flex-wrap items-center gap-2 text-sm"
                    >
                        {steps.map((step, position) => (
                            <li
                                key={step}
                                aria-current={
                                    position === stepIndex ? 'step' : undefined
                                }
                                className={
                                    position === stepIndex
                                        ? 'font-semibold'
                                        : position < stepIndex
                                          ? 'text-muted-foreground'
                                          : 'text-muted-foreground/60'
                                }
                            >
                                {position + 1} {step}
                                {position < steps.length - 1 && (
                                    <span aria-hidden="true" className="ml-2">
                                        —
                                    </span>
                                )}
                            </li>
                        ))}
                        {document?.status === 'cancelled' && (
                            <li>
                                <StatusBadge tone="muted">
                                    Cancelled
                                </StatusBadge>
                            </li>
                        )}
                    </ol>
                </section>

                <section
                    aria-label="Header"
                    className="grid grid-cols-[repeat(auto-fit,minmax(220px,1fr))] gap-4"
                >
                    <HeaderField
                        id="posting_date"
                        label="Posting date"
                        error={errors.posting_date}
                    >
                        <Input
                            id="posting_date"
                            type="date"
                            className={fieldStyle}
                            value={data.posting_date}
                            max={today()}
                            disabled={!editable}
                            aria-invalid={Boolean(errors.posting_date)}
                            onChange={(event) =>
                                set('posting_date', event.target.value)
                            }
                        />
                        {frozenUntil && editable && (
                            <p className="text-xs text-muted-foreground">
                                Stock is frozen up to {frozenUntil}.
                            </p>
                        )}
                    </HeaderField>
                    <HeaderField
                        id="partner_name"
                        label={partyLabels[data.doc_type] ?? 'Requested by'}
                        error={errors.partner_name}
                    >
                        <Input
                            id="partner_name"
                            className={fieldStyle}
                            value={data.partner_name}
                            disabled={!editable}
                            maxLength={255}
                            aria-invalid={Boolean(errors.partner_name)}
                            onChange={(event) =>
                                set('partner_name', event.target.value)
                            }
                        />
                    </HeaderField>
                    <HeaderField
                        id="reference"
                        label="Reference"
                        error={errors.reference}
                    >
                        <Input
                            id="reference"
                            className={fieldStyle}
                            value={data.reference}
                            disabled={!editable}
                            maxLength={255}
                            aria-invalid={Boolean(errors.reference)}
                            onChange={(event) =>
                                set('reference', event.target.value)
                            }
                        />
                    </HeaderField>
                    {headerFrom.includes(data.doc_type) && (
                        <HeaderField
                            id="from_location_id"
                            label="From"
                            error={errors.from_location_id}
                        >
                            <SelectBox
                                id="from_location_id"
                                className={fieldStyle}
                                value={data.from_location_id}
                                disabled={!editable}
                                placeholder="Select a location"
                                invalid={Boolean(errors.from_location_id)}
                                options={locationOptions}
                                onChange={(value) =>
                                    set('from_location_id', value)
                                }
                            />
                        </HeaderField>
                    )}
                    {headerTo.includes(data.doc_type) && (
                        <HeaderField
                            id="to_location_id"
                            label="To"
                            error={errors.to_location_id}
                        >
                            <SelectBox
                                id="to_location_id"
                                className={fieldStyle}
                                value={data.to_location_id}
                                disabled={!editable}
                                placeholder="Select a location"
                                invalid={Boolean(errors.to_location_id)}
                                options={locationOptions}
                                onChange={(value) =>
                                    set('to_location_id', value)
                                }
                            />
                        </HeaderField>
                    )}
                    {options.reasonCodes.length > 0 && (
                        <HeaderField
                            id="reason_code_id"
                            label="Reason code"
                            error={errors.reason_code_id}
                        >
                            <SelectBox
                                id="reason_code_id"
                                className={fieldStyle}
                                value={data.reason_code_id}
                                disabled={!editable}
                                placeholder="Select a reason"
                                invalid={Boolean(errors.reason_code_id)}
                                options={options.reasonCodes.map((reason) => ({
                                    value: String(reason.id),
                                    label: reason.name,
                                }))}
                                onChange={(value) =>
                                    set('reason_code_id', value)
                                }
                            />
                        </HeaderField>
                    )}
                </section>

                <section aria-labelledby="lines-heading" className="grid gap-2">
                    <div className="flex items-center justify-between">
                        <h2
                            id="lines-heading"
                            className="text-[15px] font-semibold"
                        >
                            Lines
                        </h2>
                        {editable && (
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() =>
                                    form.setData('lines', [
                                        ...data.lines,
                                        { ...emptyLine },
                                    ])
                                }
                            >
                                Add line
                            </Button>
                        )}
                    </div>
                    <FieldError message={errors.lines} />

                    {editable ? (
                        <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        <TableHead
                                            scope="col"
                                            className="min-w-56"
                                        >
                                            Item
                                        </TableHead>
                                        {isAdjustment && (
                                            <TableHead scope="col">
                                                Direction
                                            </TableHead>
                                        )}
                                        {isAdjustment && (
                                            <TableHead scope="col">
                                                Location
                                            </TableHead>
                                        )}
                                        {lotsOn && (
                                            <TableHead scope="col">
                                                Lot
                                            </TableHead>
                                        )}
                                        {lotsOn && expiryOn && (
                                            <TableHead scope="col">
                                                Expiry
                                            </TableHead>
                                        )}
                                        {serialsOn && (
                                            <TableHead scope="col">
                                                Serial
                                            </TableHead>
                                        )}
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Qty
                                        </TableHead>
                                        <TableHead scope="col">Unit</TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            In base unit
                                        </TableHead>
                                        {showCost && (
                                            <TableHead
                                                scope="col"
                                                className={numCell}
                                            >
                                                Unit cost (per unit)
                                            </TableHead>
                                        )}
                                        <TableHead scope="col">
                                            <span className="sr-only">
                                                Remove
                                            </span>
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {data.lines.map((line, position) => {
                                        const item = itemById.get(line.item_id);
                                        const err = (field: string) =>
                                            errors[
                                                'lines.' +
                                                    position +
                                                    '.' +
                                                    field
                                            ];

                                        return (
                                            <TableRow
                                                key={position}
                                                className="align-top"
                                            >
                                                <TableCell>
                                                    <SelectBox
                                                        label={
                                                            'Item, line ' +
                                                            (position + 1)
                                                        }
                                                        value={line.item_id}
                                                        placeholder="Select an item"
                                                        invalid={Boolean(
                                                            err('item_id'),
                                                        )}
                                                        options={options.items.map(
                                                            (entry) => ({
                                                                value: String(
                                                                    entry.id,
                                                                ),
                                                                label:
                                                                    entry.sku +
                                                                    ' — ' +
                                                                    entry.name,
                                                            }),
                                                        )}
                                                        onChange={(value) =>
                                                            pickItem(
                                                                position,
                                                                value,
                                                            )
                                                        }
                                                    />
                                                    <FieldError
                                                        message={err('item_id')}
                                                    />
                                                </TableCell>
                                                {isAdjustment && (
                                                    <TableCell>
                                                        <SelectBox
                                                            label={
                                                                'Direction, line ' +
                                                                (position + 1)
                                                            }
                                                            className="min-w-24"
                                                            value={
                                                                line.direction
                                                            }
                                                            invalid={Boolean(
                                                                err(
                                                                    'direction',
                                                                ),
                                                            )}
                                                            options={[
                                                                {
                                                                    value: 'gain',
                                                                    label: 'Gain',
                                                                },
                                                                {
                                                                    value: 'loss',
                                                                    label: 'Loss',
                                                                },
                                                            ]}
                                                            onChange={(value) =>
                                                                setLine(
                                                                    position,
                                                                    {
                                                                        direction:
                                                                            value as
                                                                                | 'gain'
                                                                                | 'loss',
                                                                        lot_id: '',
                                                                    },
                                                                )
                                                            }
                                                        />
                                                        <FieldError
                                                            message={err(
                                                                'direction',
                                                            )}
                                                        />
                                                    </TableCell>
                                                )}
                                                {isAdjustment && (
                                                    <TableCell>
                                                        <SelectBox
                                                            label={
                                                                'Location, line ' +
                                                                (position + 1)
                                                            }
                                                            className="min-w-36"
                                                            value={
                                                                line.location_id
                                                            }
                                                            placeholder="Select a location"
                                                            invalid={Boolean(
                                                                err(
                                                                    line.direction ===
                                                                        'loss'
                                                                        ? 'from_location_id'
                                                                        : 'to_location_id',
                                                                ),
                                                            )}
                                                            options={
                                                                locationOptions
                                                            }
                                                            onChange={(value) =>
                                                                setLine(
                                                                    position,
                                                                    {
                                                                        location_id:
                                                                            value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                    </TableCell>
                                                )}
                                                {lotsOn && (
                                                    <TableCell>
                                                        {item?.tracking ===
                                                            'lot' &&
                                                        leavesStock(
                                                            data.doc_type,
                                                            line,
                                                        ) ? (
                                                            <>
                                                                <SelectBox
                                                                    label={
                                                                        'Lot, line ' +
                                                                        (position +
                                                                            1)
                                                                    }
                                                                    className="min-w-28 font-mono text-xs"
                                                                    value={
                                                                        line.lot_id
                                                                    }
                                                                    placeholder="Select a lot"
                                                                    invalid={Boolean(
                                                                        err(
                                                                            'lot_id',
                                                                        ),
                                                                    )}
                                                                    options={options.lots
                                                                        .filter(
                                                                            (
                                                                                lot,
                                                                            ) =>
                                                                                String(
                                                                                    lot.item_id,
                                                                                ) ===
                                                                                line.item_id,
                                                                        )
                                                                        .map(
                                                                            (
                                                                                lot,
                                                                            ) => ({
                                                                                value: String(
                                                                                    lot.id,
                                                                                ),
                                                                                label:
                                                                                    lot.lot_no +
                                                                                    (lot.expiry_date
                                                                                        ? ' · ' +
                                                                                          lot.expiry_date
                                                                                        : ''),
                                                                            }),
                                                                        )}
                                                                    onChange={(
                                                                        value,
                                                                    ) =>
                                                                        setLine(
                                                                            position,
                                                                            {
                                                                                lot_id: value,
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                                <FieldError
                                                                    message={err(
                                                                        'lot_id',
                                                                    )}
                                                                />
                                                            </>
                                                        ) : item &&
                                                          item.tracking ===
                                                              'lot' ? (
                                                            <>
                                                                <Input
                                                                    aria-label={
                                                                        'Lot, line ' +
                                                                        (position +
                                                                            1)
                                                                    }
                                                                    value={
                                                                        line.lot_no
                                                                    }
                                                                    maxLength={
                                                                        64
                                                                    }
                                                                    className="min-w-28 font-mono text-xs"
                                                                    aria-invalid={Boolean(
                                                                        err(
                                                                            'lot_no',
                                                                        ),
                                                                    )}
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setLine(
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
                                                                    message={err(
                                                                        'lot_no',
                                                                    )}
                                                                />
                                                            </>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                Not tracked
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                )}
                                                {lotsOn && expiryOn && (
                                                    <TableCell>
                                                        {item?.has_expiry &&
                                                        !leavesStock(
                                                            data.doc_type,
                                                            line,
                                                        ) ? (
                                                            <>
                                                                <Input
                                                                    type="date"
                                                                    aria-label={
                                                                        'Expiry, line ' +
                                                                        (position +
                                                                            1)
                                                                    }
                                                                    value={
                                                                        line.expiry_date
                                                                    }
                                                                    aria-invalid={Boolean(
                                                                        err(
                                                                            'expiry_date',
                                                                        ),
                                                                    )}
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setLine(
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
                                                                    message={err(
                                                                        'expiry_date',
                                                                    )}
                                                                />
                                                            </>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                )}
                                                {serialsOn && (
                                                    <TableCell>
                                                        {item?.tracking ===
                                                        'serial' ? (
                                                            <>
                                                                <Input
                                                                    aria-label={
                                                                        'Serial number, line ' +
                                                                        (position +
                                                                            1)
                                                                    }
                                                                    value={
                                                                        line.serial_no
                                                                    }
                                                                    maxLength={
                                                                        100
                                                                    }
                                                                    className="min-w-28 font-mono text-xs"
                                                                    aria-invalid={Boolean(
                                                                        err(
                                                                            'serial_no',
                                                                        ),
                                                                    )}
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setLine(
                                                                            position,
                                                                            {
                                                                                serial_no:
                                                                                    event
                                                                                        .target
                                                                                        .value,
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                                <FieldError
                                                                    message={err(
                                                                        'serial_no',
                                                                    )}
                                                                />
                                                            </>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                )}
                                                <TableCell>
                                                    <Input
                                                        type="number"
                                                        inputMode="decimal"
                                                        min={0}
                                                        step="0.0001"
                                                        aria-label={
                                                            'Quantity, line ' +
                                                            (position + 1)
                                                        }
                                                        value={line.qty}
                                                        className="min-w-24 text-right tabular-nums"
                                                        aria-invalid={Boolean(
                                                            err('qty'),
                                                        )}
                                                        onChange={(event) =>
                                                            setLine(position, {
                                                                qty: event
                                                                    .target
                                                                    .value,
                                                            })
                                                        }
                                                    />
                                                    <FieldError
                                                        message={err('qty')}
                                                    />
                                                </TableCell>
                                                <TableCell>
                                                    <UomSelect
                                                        item={item}
                                                        line={position}
                                                        value={line.uom_id}
                                                        invalid={Boolean(
                                                            err('uom_id'),
                                                        )}
                                                        onChange={(value) =>
                                                            setLine(position, {
                                                                uom_id: value,
                                                            })
                                                        }
                                                    />
                                                    <FieldError
                                                        message={err('uom_id')}
                                                    />
                                                </TableCell>
                                                <TableCell
                                                    className={
                                                        numCell +
                                                        ' pt-4 text-muted-foreground'
                                                    }
                                                >
                                                    <BasePreview
                                                        item={item}
                                                        line={line}
                                                    />
                                                </TableCell>
                                                {showCost && (
                                                    <TableCell>
                                                        {takesCost(
                                                            data.doc_type,
                                                            line,
                                                        ) ? (
                                                            <>
                                                                <Input
                                                                    type="number"
                                                                    inputMode="decimal"
                                                                    min={0}
                                                                    step="0.000001"
                                                                    aria-label={
                                                                        'Unit cost, line ' +
                                                                        (position +
                                                                            1)
                                                                    }
                                                                    value={
                                                                        line.unit_cost
                                                                    }
                                                                    className="min-w-28 text-right tabular-nums"
                                                                    placeholder="Item cost"
                                                                    aria-invalid={Boolean(
                                                                        err(
                                                                            'unit_cost',
                                                                        ),
                                                                    )}
                                                                    onChange={(
                                                                        event,
                                                                    ) =>
                                                                        setLine(
                                                                            position,
                                                                            {
                                                                                unit_cost:
                                                                                    event
                                                                                        .target
                                                                                        .value,
                                                                            },
                                                                        )
                                                                    }
                                                                />
                                                                <FieldError
                                                                    message={err(
                                                                        'unit_cost',
                                                                    )}
                                                                />
                                                            </>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                —
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                )}
                                                <TableCell>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        disabled={
                                                            data.lines
                                                                .length === 1
                                                        }
                                                        aria-label={
                                                            'Remove line ' +
                                                            (position + 1)
                                                        }
                                                        onClick={() =>
                                                            form.setData(
                                                                'lines',
                                                                data.lines.filter(
                                                                    (_, at) =>
                                                                        at !==
                                                                        position,
                                                                ),
                                                            )
                                                        }
                                                    >
                                                        Remove
                                                    </Button>
                                                </TableCell>
                                            </TableRow>
                                        );
                                    })}
                                </TableBody>
                            </Table>
                        </div>
                    ) : (
                        <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                            <Table>
                                <TableHeader className="bg-muted/60">
                                    <TableRow>
                                        <TableHead scope="col">Item</TableHead>
                                        {lotsOn && (
                                            <TableHead scope="col">
                                                Lot
                                            </TableHead>
                                        )}
                                        {lotsOn && expiryOn && (
                                            <TableHead scope="col">
                                                Expiry
                                            </TableHead>
                                        )}
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Qty
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            In base unit
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Unit cost
                                        </TableHead>
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Amount
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {document?.lines.map((line, position) => (
                                        <TableRow key={line.id ?? position}>
                                            <TableCell className="font-medium">
                                                {line.item_label}
                                            </TableCell>
                                            {lotsOn && (
                                                <TableCell className="font-mono text-xs">
                                                    {line.lot_no ??
                                                        'Not tracked'}
                                                </TableCell>
                                            )}
                                            {lotsOn && expiryOn && (
                                                <TableCell>
                                                    {line.expiry_date ?? '—'}
                                                </TableCell>
                                            )}
                                            <TableCell className={numCell}>
                                                {qty(line.qty)}{' '}
                                                {line.uom_symbol}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {qty(line.qty_base)}{' '}
                                                {line.base_uom_symbol}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.unit_cost === null &&
                                                line.estimated_unit_cost ? (
                                                    <span title="Unit cost missing; the item cost will be used">
                                                        {
                                                            line.estimated_unit_cost
                                                        }
                                                        /{line.base_uom_symbol}{' '}
                                                        (item cost)
                                                    </span>
                                                ) : (
                                                    money(line.unit_cost)
                                                )}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {money(line.amount)}
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {document && document.total !== null && (
                                        <TableRow className="font-semibold">
                                            <TableCell colSpan={columns - 1}>
                                                Total
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {money(document.total)}
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                        </div>
                    )}
                </section>
            </form>

            <div className="grid max-w-6xl gap-4 lg:grid-cols-3">
                {journalPreview && (
                    <section
                        aria-labelledby="journal"
                        className="grid content-start gap-2 rounded-lg border border-border p-4"
                    >
                        <h2 id="journal" className="text-[15px] font-semibold">
                            Journal entry on posting
                        </h2>
                        <dl className="grid gap-1 text-sm">
                            <div className="flex justify-between gap-3">
                                <dt>Dr {journalPreview.debit}</dt>
                                <dd className="tabular-nums">
                                    {money(journalPreview.amount)}
                                </dd>
                            </div>
                            <div className="flex justify-between gap-3">
                                <dt>Cr {journalPreview.credit}</dt>
                                <dd className="tabular-nums">
                                    {money(journalPreview.amount)}
                                </dd>
                            </div>
                        </dl>
                        <p className="text-xs text-muted-foreground">
                            Queued for the general ledger. Accounts come from
                            each item&apos;s category.
                        </p>
                    </section>
                )}
                {checks.length > 0 && (
                    <section
                        aria-labelledby="checks"
                        className="grid content-start gap-2 rounded-lg border border-border p-4"
                    >
                        <h2 id="checks" className="text-[15px] font-semibold">
                            Checks before posting
                        </h2>
                        <ul className="grid gap-1 text-sm">
                            {checks.map((check, position) => (
                                <li
                                    key={position}
                                    className={
                                        check.ok && !check.warning
                                            ? 'text-green-700 dark:text-green-400'
                                            : 'text-amber-700 dark:text-amber-400'
                                    }
                                >
                                    <span aria-hidden="true">
                                        {check.ok && !check.warning ? '✓' : '!'}
                                    </span>
                                    <span className="sr-only">
                                        {check.ok && !check.warning
                                            ? 'Passed: '
                                            : 'Warning: '}
                                    </span>{' '}
                                    {check.message}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                {activity.length > 0 && (
                    <section
                        aria-labelledby="activity"
                        className="grid content-start gap-2 rounded-lg border border-border p-4"
                    >
                        <h2 id="activity" className="text-[15px] font-semibold">
                            Activity
                        </h2>
                        <ul className="grid gap-1.5 text-sm">
                            {activity.map((entry, position) => (
                                <li key={position}>
                                    <span className="text-xs text-muted-foreground">
                                        {entry.at}
                                    </span>{' '}
                                    <span className="font-medium">
                                        {entry.user}
                                    </span>{' '}
                                    {entry.description}
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}

function HeaderField({
    id,
    label,
    error,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div className="grid content-start gap-2">
            <Label
                htmlFor={id}
                data-invalid={Boolean(error) || undefined}
                className={invalidLabel}
            >
                {label}
            </Label>
            {children}
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function UomSelect({
    item,
    line,
    value,
    invalid,
    onChange,
}: {
    item: DocumentItemOption | undefined;
    line: number;
    value: string;
    invalid: boolean;
    onChange: (value: string) => void;
}) {
    return (
        <SelectBox
            label={'Unit, line ' + (line + 1)}
            className="min-w-24"
            value={value}
            disabled={!item}
            invalid={invalid}
            options={(item?.uoms ?? []).map((uom) => ({
                value: String(uom.id),
                label: uom.symbol,
            }))}
            onChange={onChange}
        />
    );
}

function BasePreview({
    item,
    line,
}: {
    item: DocumentItemOption | undefined;
    line: LineForm;
}) {
    if (!item) {
        return <>—</>;
    }

    const uoms = item.uoms;
    const base = uoms.find((uom) => uom.id === item.base_uom_id);
    const chosen = uoms.find((uom) => String(uom.id) === line.uom_id);
    const factor =
        line.uom_id === String(item.base_uom_id) ? '1' : chosen?.factor;
    const preview = previewBase(line.qty, factor);

    return <>{preview ? preview + ' ' + (base?.symbol ?? '') : '—'}</>;
}
