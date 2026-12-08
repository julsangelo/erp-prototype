import { Link, router, useForm, usePage } from '@inertiajs/react';
import type { ReactNode, SubmitEvent } from 'react';
import {
    ConfirmButton,
    FieldError,
    fieldStyle,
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
import { money } from '@/lib/inventory-format';
import { show as showDocument } from '@/routes/inventory/documents';
import { show as showBom } from '@/routes/manufacturing/boms';
import {
    cancel,
    close,
    hours,
    index,
    issue,
    output,
    release,
    returnMethod,
    show,
    store,
} from '@/routes/manufacturing/orders';
import { orderStatusTones } from '@/types/manufacturing';
import type {
    OrderCost,
    OrderDetail,
    OrderMaterial,
    OrderOperation,
    OrderOptions,
    OrderOutput,
} from '@/types/manufacturing';

type Props = {
    order: OrderDetail | null;
    materials: OrderMaterial[];
    operations: OrderOperation[];
    outputs: OrderOutput[];
    childOrders: {
        id: number;
        number: string;
        item: string;
        qty: string;
        status: string;
        status_label: string;
    }[];
    cost: OrderCost | null;
    options: OrderOptions;
    defaults: {
        item_id: number | null;
        planned_date: string | null;
        location_id: number | null;
    };
    can: { manage: boolean; complete: boolean };
};

const steps = [
    { key: 'draft', label: 'Draft' },
    { key: 'released', label: 'Released', note: 'materials reserved' },
    { key: 'in_progress', label: 'In progress', note: 'first issue posted' },
    { key: 'completed', label: 'Completed', note: 'output posted' },
    { key: 'closed', label: 'Closed', note: 'cost final, read-only' },
];

export default function ProductionOrderShow(props: Props) {
    const { order } = props;

    return (
        <AppLayout
            title={order ? order.number : 'New production order'}
            breadcrumbs={[
                { label: 'Manufacturing' },
                { label: 'Production orders', href: index().url },
                { label: order ? order.number : 'New' },
            ]}
        >
            {order ? (
                <OrderDetailView {...props} order={order} />
            ) : (
                <CreateOrder
                    options={props.options}
                    defaults={props.defaults}
                />
            )}
        </AppLayout>
    );
}

function Card({
    title,
    aside,
    children,
}: {
    title: string;
    aside?: ReactNode;
    children: ReactNode;
}) {
    return (
        <section className="grid gap-3 rounded-md border border-border p-4">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-base font-semibold">{title}</h2>
                {aside && (
                    <span className="text-sm text-muted-foreground">
                        {aside}
                    </span>
                )}
            </div>
            {children}
        </section>
    );
}

function GeneralErrors() {
    const errors = usePage().props.errors as Record<string, string>;
    const messages = Object.entries(errors).filter(
        ([key]) =>
            key === 'order' ||
            key === 'document' ||
            key.startsWith('lines') ||
            key.startsWith('return_lines') ||
            key.startsWith('operations') ||
            key === 'posting_date' ||
            key === 'idempotency_key',
    );

    if (messages.length === 0) {
        return null;
    }

    return (
        <div
            role="alert"
            className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
        >
            {messages.map(([key, message]) => (
                <p key={key}>{message}</p>
            ))}
        </div>
    );
}

function CreateOrder({
    options,
    defaults,
}: {
    options: OrderOptions;
    defaults: Props['defaults'];
}) {
    const location = String(defaults.location_id ?? '');
    const form = useForm({
        item_id: String(defaults.item_id ?? ''),
        planned_qty: '',
        planned_date: defaults.planned_date ?? '',
        source_location_id: location,
        output_location_id: location,
        notes: '',
    });
    const { data, setData, errors } = form;
    const item = options.items.find(
        (entry) => String(entry.id) === data.item_id,
    );
    const locations = options.locations.map((entry) => ({
        value: String(entry.id),
        label: entry.label,
    }));

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(store());
    }

    return (
        <>
            <PageHeader
                title="New production order"
                subtitle="The order is created as a draft. Releasing it copies the active BOM, reserves materials and creates child orders for sub-assemblies."
            />
            <form onSubmit={submit} noValidate className="grid max-w-3xl gap-5">
                <Card title="Order">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid gap-1.5 sm:col-span-2">
                            <Label htmlFor="item_id">Product</Label>
                            <SelectBox
                                id="item_id"
                                value={data.item_id}
                                placeholder="Products with an active BOM"
                                invalid={Boolean(errors.item_id)}
                                options={options.items.map((entry) => ({
                                    value: String(entry.id),
                                    label:
                                        entry.sku +
                                        ' · ' +
                                        entry.name +
                                        ' (' +
                                        entry.bom +
                                        ')',
                                }))}
                                onChange={(value) => setData('item_id', value)}
                            />
                            <FieldError message={errors.item_id} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="planned_qty">
                                Quantity{item ? ' (' + item.uom + ')' : ''}
                            </Label>
                            <Input
                                id="planned_qty"
                                inputMode="decimal"
                                value={data.planned_qty}
                                aria-invalid={Boolean(errors.planned_qty)}
                                onChange={(event) =>
                                    setData('planned_qty', event.target.value)
                                }
                                className={fieldStyle}
                            />
                            <FieldError message={errors.planned_qty} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="planned_date">Due date</Label>
                            <Input
                                id="planned_date"
                                type="date"
                                value={data.planned_date}
                                aria-invalid={Boolean(errors.planned_date)}
                                onChange={(event) =>
                                    setData('planned_date', event.target.value)
                                }
                                className={fieldStyle}
                            />
                            <FieldError message={errors.planned_date} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="source_location_id">
                                Materials from
                            </Label>
                            <SelectBox
                                id="source_location_id"
                                value={data.source_location_id}
                                options={locations}
                                invalid={Boolean(errors.source_location_id)}
                                onChange={(value) =>
                                    setData('source_location_id', value)
                                }
                            />
                            <FieldError message={errors.source_location_id} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="output_location_id">
                                Put output away to
                            </Label>
                            <SelectBox
                                id="output_location_id"
                                value={data.output_location_id}
                                options={locations}
                                invalid={Boolean(errors.output_location_id)}
                                onChange={(value) =>
                                    setData('output_location_id', value)
                                }
                            />
                            <FieldError message={errors.output_location_id} />
                        </div>
                        <div className="grid gap-1.5 sm:col-span-2">
                            <Label htmlFor="notes">Notes</Label>
                            <Input
                                id="notes"
                                value={data.notes}
                                onChange={(event) =>
                                    setData('notes', event.target.value)
                                }
                                className={fieldStyle}
                            />
                        </div>
                    </div>
                </Card>
                <div className="flex justify-end gap-2">
                    <Button asChild variant="outline">
                        <Link href={index().url}>Cancel</Link>
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        Create draft order
                    </Button>
                </div>
            </form>
        </>
    );
}

function OrderDetailView({
    order,
    materials,
    operations,
    outputs,
    childOrders,
    cost,
    options,
    can,
}: Props & { order: OrderDetail }) {
    const running = ['released', 'in_progress', 'completed'].includes(
        order.status,
    );
    const manage = can.manage && running;
    const openMaterial = materials.filter(
        (material) =>
            material.consumption === 'manual' &&
            material.open_to_return !== null,
    );
    const atSubcontractor = order.subcontract?.at_subcontractor ?? [];
    const canClose =
        order.status === 'completed' &&
        openMaterial.length === 0 &&
        atSubcontractor.length === 0;
    const stepIndex = steps.findIndex((step) => step.key === order.status);

    return (
        <>
            <PageHeader
                title={
                    order.item.name +
                    ' × ' +
                    order.planned_qty +
                    ' ' +
                    order.uom
                }
                subtitle={
                    <>
                        <span className="font-mono">{order.number}</span> ·{' '}
                        <Link
                            href={showBom(order.bom.id).url}
                            className="underline-offset-2 hover:underline"
                        >
                            {order.bom.label}
                        </Link>
                        {order.bom.snapshot ? ' (copied at release)' : ''} · due{' '}
                        {order.planned_date}
                        {order.parent && (
                            <>
                                {' '}
                                · child of{' '}
                                <Link
                                    href={show(order.parent.id).url}
                                    className="hover:underline"
                                >
                                    {order.parent.number}
                                </Link>
                            </>
                        )}
                    </>
                }
                actions={
                    <>
                        {order.order_type === 'subcontract' && (
                            <StatusBadge tone="info">Subcontract</StatusBadge>
                        )}
                        <StatusBadge
                            tone={orderStatusTones[order.status] ?? 'muted'}
                        >
                            {order.status_label}
                        </StatusBadge>
                        {can.manage && order.status === 'draft' && (
                            <ConfirmButton
                                label="Release"
                                title={'Release ' + order.number + '?'}
                                description="The active BOM is copied into the order, available materials are reserved and child orders are created for sub-assemblies."
                                onConfirm={() => router.post(release(order.id))}
                            />
                        )}
                        {can.manage &&
                            ['draft', 'released'].includes(order.status) && (
                                <ConfirmButton
                                    label="Cancel order"
                                    variant="outline"
                                    title={'Cancel ' + order.number + '?'}
                                    description="Reservations are released and draft or released child orders are cancelled too."
                                    onConfirm={() =>
                                        router.post(cancel(order.id))
                                    }
                                />
                            )}
                        {can.complete && running && (
                            <ConfirmButton
                                label="Close order"
                                disabled={!canClose}
                                title={'Close ' + order.number + '?'}
                                description="Labour and overhead are applied, the variance is posted and the order becomes read-only."
                                onConfirm={() => router.post(close(order.id))}
                            />
                        )}
                    </>
                }
            />
            {order.subcontract && (
                <p className="text-sm text-muted-foreground">
                    Subcontract order at {order.subcontract.consume_location}:
                    components are sent and finished goods received from its
                    purchase order.
                    {atSubcontractor.length > 0 &&
                        ' At the subcontractor: ' +
                            atSubcontractor
                                .map(
                                    (row) =>
                                        row.sku + ' ' + row.qty + ' ' + row.uom,
                                )
                                .join(', ') +
                            '.'}
                </p>
            )}
            {can.complete && running && !canClose && (
                <p className="text-sm text-muted-foreground">
                    {order.status !== 'completed'
                        ? 'Close is available after output is posted and unused material is returned.'
                        : atSubcontractor.length > 0
                          ? 'Return or write off components still at the subcontractor before closing.'
                          : 'Return unused material before closing: ' +
                            openMaterial
                                .map(
                                    (material) =>
                                        material.sku +
                                        ' ' +
                                        material.open_to_return,
                                )
                                .join(', ') +
                            '.'}
                </p>
            )}
            <GeneralErrors />
            <ol aria-label="Order status" className="grid gap-2 sm:grid-cols-5">
                {steps.map((step, position) => {
                    const done =
                        order.status !== 'cancelled' && position <= stepIndex;

                    return (
                        <li
                            key={step.key}
                            aria-current={
                                position === stepIndex ? 'step' : undefined
                            }
                            className={
                                'grid gap-0.5 rounded-md border px-3 py-2 text-sm ' +
                                (done
                                    ? 'border-foreground/30 bg-muted/50'
                                    : 'border-border text-muted-foreground')
                            }
                        >
                            <span className="font-medium">{step.label}</span>
                            <span className="text-xs text-muted-foreground">
                                {step.key === 'draft'
                                    ? order.created_at
                                    : step.key === 'released' &&
                                        order.released_at
                                      ? order.released_at
                                      : step.key === 'closed' && order.closed_at
                                        ? order.closed_at
                                        : step.note}
                            </span>
                        </li>
                    );
                })}
            </ol>
            {order.status === 'cancelled' && (
                <p className="text-sm text-muted-foreground">
                    This order is cancelled; its reservations were released.
                </p>
            )}

            <Card
                title="Materials"
                aside={
                    childOrders.length > 0 && (
                        <>
                            {childOrders.map((child, position) => (
                                <span key={child.id}>
                                    {position > 0 && ', '}
                                    Child order{' '}
                                    <Link
                                        href={show(child.id).url}
                                        className="font-mono underline-offset-2 hover:underline"
                                    >
                                        {child.number}
                                    </Link>{' '}
                                    makes {child.item} · {child.status_label}
                                </span>
                            ))}
                        </>
                    )
                }
            >
                {materials.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        Materials are copied from the active BOM when the order
                        is released.
                    </p>
                ) : (
                    <MaterialsTable materials={materials} />
                )}
                <p className="text-xs text-muted-foreground">
                    Backflushed materials are consumed when output is posted:
                    quantity per unit × (good + scrap).
                </p>
            </Card>

            {manage && materials.length > 0 && (
                <div className="grid gap-5 lg:grid-cols-2">
                    <IssueForm order={order} materials={materials} />
                    <ReturnForm order={order} materials={materials} />
                </div>
            )}

            <div className="grid gap-5 lg:grid-cols-2">
                {manage ? (
                    <OutputForm order={order} options={options} />
                ) : (
                    <Card
                        title="Output"
                        aside={
                            'Posted ' +
                            order.produced_qty +
                            ' of ' +
                            order.planned_qty
                        }
                    >
                        <p className="text-sm text-muted-foreground">
                            Good {order.produced_qty} {order.uom} · scrap{' '}
                            {order.scrapped_qty} {order.uom}
                        </p>
                    </Card>
                )}
                {cost && (
                    <Card title="Cost: planned vs actual">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead scope="col" />
                                    <TableHead scope="col" className={numCell}>
                                        Planned
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Actual to date
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {(order.order_type === 'subcontract'
                                    ? ([
                                          'materials',
                                          'external',
                                          'total',
                                      ] as const)
                                    : ([
                                          'materials',
                                          'labour',
                                          'overhead',
                                          'total',
                                      ] as const)
                                ).map((key) => (
                                    <TableRow key={key}>
                                        <TableCell
                                            className={
                                                key === 'total'
                                                    ? 'font-semibold'
                                                    : ''
                                            }
                                        >
                                            {key === 'total'
                                                ? 'Total'
                                                : key === 'labour'
                                                  ? 'Direct labour'
                                                  : key === 'external'
                                                    ? 'Subcontract fee'
                                                    : key[0].toUpperCase() +
                                                      key.slice(1)}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            ₱{money(cost.planned[key])}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            ₱{money(cost.actual[key])}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                <TableRow>
                                    <TableCell>Output to stock</TableCell>
                                    <TableCell className={numCell}>
                                        ₱{cost.planned.unit_cost} / {order.uom}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        ₱{money(cost.actual.output)}
                                    </TableCell>
                                </TableRow>
                                <TableRow>
                                    <TableCell>In WIP now</TableCell>
                                    <TableCell />
                                    <TableCell className={numCell}>
                                        ₱{money(cost.actual.wip)}
                                    </TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>
                        <p className="text-xs text-muted-foreground">
                            {order.variance !== null
                                ? 'Closed with a variance of ₱' +
                                  order.variance +
                                  ' (Dr/Cr production variance vs WIP).'
                                : 'On close, labour and overhead not yet booked are applied and any difference posts as a variance.'}
                        </p>
                    </Card>
                )}
            </div>

            {operations.length > 0 && (
                <HoursForm
                    order={order}
                    operations={operations}
                    editable={manage}
                />
            )}

            {outputs.length > 0 && (
                <Card title="Posted output">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">When</TableHead>
                                <TableHead scope="col">Document</TableHead>
                                <TableHead scope="col">Lot</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Good
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Scrap
                                </TableHead>
                                {cost && (
                                    <TableHead scope="col" className={numCell}>
                                        Value (₱)
                                    </TableHead>
                                )}
                                <TableHead scope="col">By</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {outputs.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>{row.posted_at}</TableCell>
                                    <TableCell>
                                        {row.document ? (
                                            <Link
                                                href={
                                                    showDocument(
                                                        row.document.id,
                                                    ).url
                                                }
                                                className="font-mono text-xs hover:underline"
                                            >
                                                {row.document.number}
                                            </Link>
                                        ) : (
                                            '—'
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {row.lot ?? '—'}
                                        {row.qc_hold && (
                                            <StatusBadge
                                                tone="warning"
                                                className="ml-2"
                                            >
                                                QC hold
                                            </StatusBadge>
                                        )}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.good_qty}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.scrap_qty}
                                        {row.scrap_qty !== '0' && (
                                            <span className="block text-xs text-muted-foreground">
                                                {row.scrap_kind}
                                            </span>
                                        )}
                                    </TableCell>
                                    {cost && (
                                        <TableCell className={numCell}>
                                            {money(row.value)}
                                        </TableCell>
                                    )}
                                    <TableCell>{row.by}</TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </Card>
            )}
        </>
    );
}

function MaterialsTable({ materials }: { materials: OrderMaterial[] }) {
    return (
        <div className="min-w-0 rounded-md border border-border">
            <Table>
                <TableHeader className="bg-muted/60">
                    <TableRow>
                        <TableHead scope="col">Component</TableHead>
                        <TableHead scope="col">Method</TableHead>
                        <TableHead scope="col" className={numCell}>
                            Required
                        </TableHead>
                        <TableHead scope="col" className={numCell}>
                            Reserved
                        </TableHead>
                        <TableHead scope="col" className={numCell}>
                            Issued
                        </TableHead>
                        <TableHead scope="col" className={numCell}>
                            Returned
                        </TableHead>
                        <TableHead scope="col">Status</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {materials.map((material) => (
                        <TableRow key={material.id}>
                            <TableCell>
                                {material.item}
                                <span className="block text-xs text-muted-foreground">
                                    <span className="font-mono">
                                        {material.sku}
                                    </span>
                                    {material.child_order && (
                                        <>
                                            {' · child order '}
                                            <Link
                                                href={
                                                    show(
                                                        material.child_order.id,
                                                    ).url
                                                }
                                                className="font-mono hover:underline"
                                            >
                                                {material.child_order.number}
                                            </Link>
                                        </>
                                    )}
                                </span>
                            </TableCell>
                            <TableCell>{material.consumption_label}</TableCell>
                            <TableCell className={numCell}>
                                {material.required} {material.uom}
                            </TableCell>
                            <TableCell className={numCell}>
                                {material.reserved}
                            </TableCell>
                            <TableCell className={numCell}>
                                {material.issued}
                            </TableCell>
                            <TableCell className={numCell}>
                                {material.returned}
                            </TableCell>
                            <TableCell>
                                <StatusBadge tone={material.status_tone}>
                                    {material.status_label}
                                </StatusBadge>
                            </TableCell>
                        </TableRow>
                    ))}
                </TableBody>
            </Table>
        </div>
    );
}

function QtyRows({
    rows,
    values,
    onChange,
    prefix,
    errors,
}: {
    rows: { id: number; label: string; hint: string }[];
    values: Record<number, string>;
    onChange: (id: number, value: string) => void;
    prefix: string;
    errors: Record<string, string | undefined>;
}) {
    return (
        <div className="grid gap-2">
            {rows.map((row, position) => (
                <div
                    key={row.id}
                    className="grid grid-cols-[minmax(0,1fr)_130px] items-center gap-2"
                >
                    <label htmlFor={prefix + row.id} className="text-sm">
                        {row.label}
                        <span className="block text-xs text-muted-foreground">
                            {row.hint}
                        </span>
                    </label>
                    <div className="grid gap-1">
                        <Input
                            id={prefix + row.id}
                            inputMode="decimal"
                            value={values[row.id] ?? ''}
                            aria-invalid={Boolean(
                                errors[prefix + position + '.qty'],
                            )}
                            onChange={(event) =>
                                onChange(row.id, event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <FieldError
                            message={errors[prefix + position + '.qty']}
                        />
                    </div>
                </div>
            ))}
        </div>
    );
}

function IssueForm({
    order,
    materials,
}: {
    order: OrderDetail;
    materials: OrderMaterial[];
}) {
    const manual = materials.filter(
        (material) => material.consumption === 'manual',
    );
    const form = useForm<{ qty: Record<number, string> }>({
        qty: Object.fromEntries(
            manual.map((material) => [
                material.id,
                material.to_issue === '0' ? '' : material.to_issue,
            ]),
        ),
    });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            lines: manual.map((material) => ({
                material_id: material.id,
                qty: values.qty[material.id] || '0',
            })),
        }));
        form.submit(issue(order.id), { preserveScroll: true });
    }

    return (
        <Card title="Issue materials" aside={'from ' + order.source_location}>
            {manual.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Every material is backflushed.
                </p>
            ) : (
                <form onSubmit={submit} className="grid gap-3" noValidate>
                    <QtyRows
                        prefix="lines."
                        errors={
                            form.errors as Record<string, string | undefined>
                        }
                        rows={manual.map((material) => ({
                            id: material.id,
                            label: material.item,
                            hint:
                                'Required ' +
                                material.required +
                                ' · issued ' +
                                material.issued +
                                ' ' +
                                material.uom,
                        }))}
                        values={form.data.qty}
                        onChange={(id, value) =>
                            form.setData('qty', {
                                ...form.data.qty,
                                [id]: value,
                            })
                        }
                    />
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing}
                        >
                            Post issue
                        </Button>
                    </div>
                </form>
            )}
        </Card>
    );
}

function ReturnForm({
    order,
    materials,
}: {
    order: OrderDetail;
    materials: OrderMaterial[];
}) {
    const returnable = materials.filter(
        (material) => Number(material.returnable) > 0,
    );
    const form = useForm<{ qty: Record<number, string> }>({
        qty: Object.fromEntries(
            returnable.map((material) => [material.id, '']),
        ),
    });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            return_lines: returnable.map((material) => ({
                material_id: material.id,
                qty: values.qty[material.id] || '0',
            })),
        }));
        form.submit(returnMethod(order.id), {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }

    return (
        <Card title="Return unused" aside={'to ' + order.source_location}>
            {returnable.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Nothing issued that could be returned.
                </p>
            ) : (
                <form onSubmit={submit} className="grid gap-3" noValidate>
                    <QtyRows
                        prefix="return_lines."
                        errors={
                            form.errors as Record<string, string | undefined>
                        }
                        rows={returnable.map((material) => ({
                            id: material.id,
                            label: material.item,
                            hint:
                                'Up to ' +
                                material.returnable +
                                ' ' +
                                material.uom +
                                (material.open_to_return
                                    ? ' · ' +
                                      material.open_to_return +
                                      ' not used by output'
                                    : ''),
                        }))}
                        values={form.data.qty}
                        onChange={(id, value) =>
                            form.setData('qty', {
                                ...form.data.qty,
                                [id]: value,
                            })
                        }
                    />
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            size="sm"
                            variant="outline"
                            disabled={form.processing}
                        >
                            Post return
                        </Button>
                    </div>
                </form>
            )}
        </Card>
    );
}

function OutputForm({
    order,
    options,
}: {
    order: OrderDetail;
    options: OrderOptions;
}) {
    const form = useForm({
        good_qty: order.remaining_qty === '0' ? '' : order.remaining_qty,
        scrap_qty: '',
        scrap_kind: 'normal',
        output_location_id: String(order.output_location_id),
        expiry_date: '',
    });
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            ...values,
            expiry_date: values.expiry_date || null,
        }));
        form.submit(output(order.id), {
            preserveScroll: true,
            onSuccess: () => form.reset('scrap_qty'),
        });
    }

    return (
        <Card
            title="Record output"
            aside={
                'Posted so far: ' +
                order.produced_qty +
                ' of ' +
                order.planned_qty
            }
        >
            <form onSubmit={submit} className="grid gap-3" noValidate>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1.5">
                        <Label htmlFor="good_qty">Good qty ({order.uom})</Label>
                        <Input
                            id="good_qty"
                            inputMode="decimal"
                            value={data.good_qty}
                            aria-invalid={Boolean(errors.good_qty)}
                            onChange={(event) =>
                                setData('good_qty', event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <FieldError message={errors.good_qty} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="scrap_qty">
                            Scrap qty ({order.uom})
                        </Label>
                        <Input
                            id="scrap_qty"
                            inputMode="decimal"
                            value={data.scrap_qty}
                            aria-invalid={Boolean(errors.scrap_qty)}
                            onChange={(event) =>
                                setData('scrap_qty', event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <FieldError message={errors.scrap_qty} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="scrap_kind">Scrap reason</Label>
                        <SelectBox
                            id="scrap_kind"
                            value={data.scrap_kind}
                            options={[
                                {
                                    value: 'normal',
                                    label: 'Normal: stays in product cost',
                                },
                                {
                                    value: 'abnormal',
                                    label: 'Abnormal: expensed as loss',
                                },
                            ]}
                            onChange={(value) => setData('scrap_kind', value)}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="output_location_id">Put away to</Label>
                        <SelectBox
                            id="output_location_id"
                            value={data.output_location_id}
                            invalid={Boolean(errors.output_location_id)}
                            options={options.locations.map((location) => ({
                                value: String(location.id),
                                label: location.label,
                            }))}
                            onChange={(value) =>
                                setData('output_location_id', value)
                            }
                        />
                        <FieldError message={errors.output_location_id} />
                    </div>
                    {order.item.lot_tracked && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="lot">Lot</Label>
                            <Input
                                id="lot"
                                readOnly
                                value="Numbered automatically"
                                className={fieldStyle}
                            />
                        </div>
                    )}
                    {order.item.has_expiry && (
                        <div className="grid gap-1.5">
                            <Label htmlFor="expiry_date">
                                Expiry (blank = shelf life)
                            </Label>
                            <Input
                                id="expiry_date"
                                type="date"
                                value={data.expiry_date}
                                aria-invalid={Boolean(errors.expiry_date)}
                                onChange={(event) =>
                                    setData('expiry_date', event.target.value)
                                }
                                className={fieldStyle}
                            />
                            <FieldError message={errors.expiry_date} />
                        </div>
                    )}
                </div>
                <div className="flex justify-end">
                    <Button type="submit" size="sm" disabled={form.processing}>
                        Post output
                    </Button>
                </div>
            </form>
        </Card>
    );
}

function HoursForm({
    order,
    operations,
    editable,
}: {
    order: OrderDetail;
    operations: OrderOperation[];
    editable: boolean;
}) {
    const form = useForm<{ hours: Record<number, string> }>({
        hours: Object.fromEntries(
            operations.map((operation) => [
                operation.id,
                operation.has_actual ? operation.actual_hours : '',
            ]),
        ),
    });
    const showCost = operations.some(
        (operation) => operation.applied_cost !== null,
    );

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            operations: operations.map((operation) => ({
                id: operation.id,
                actual_hours: values.hours[operation.id] || '0',
            })),
        }));
        form.submit(hours(order.id), { preserveScroll: true });
    }

    return (
        <Card
            title={'Booked hours · ' + order.number}
            aside="Dr WIP, Cr Applied labour / Applied overhead when hours are booked."
        >
            <form onSubmit={submit} className="grid gap-3" noValidate>
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Work center</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Planned
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Actual (h)
                            </TableHead>
                            {showCost && (
                                <TableHead scope="col" className={numCell}>
                                    Applied cost (₱)
                                </TableHead>
                            )}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {operations.map((operation) => (
                            <TableRow key={operation.id}>
                                <TableCell>
                                    <span className="font-mono text-xs">
                                        {operation.work_center}
                                    </span>
                                    <span className="block text-xs text-muted-foreground">
                                        {operation.work_center_name}
                                    </span>
                                </TableCell>
                                <TableCell className={numCell}>
                                    {operation.planned_hours} h
                                </TableCell>
                                <TableCell className={numCell}>
                                    {editable ? (
                                        <Input
                                            aria-label={
                                                'Actual hours ' +
                                                operation.work_center
                                            }
                                            inputMode="decimal"
                                            value={
                                                form.data.hours[operation.id] ??
                                                ''
                                            }
                                            onChange={(event) =>
                                                form.setData('hours', {
                                                    ...form.data.hours,
                                                    [operation.id]:
                                                        event.target.value,
                                                })
                                            }
                                            className={
                                                fieldStyle +
                                                ' ml-auto w-24 text-right'
                                            }
                                        />
                                    ) : operation.has_actual ? (
                                        operation.actual_hours + ' h'
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                                {showCost && (
                                    <TableCell className={numCell}>
                                        {operation.applied_cost === '0.00'
                                            ? '—'
                                            : money(operation.applied_cost)}
                                    </TableCell>
                                )}
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
                {editable && (
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            size="sm"
                            variant="outline"
                            disabled={form.processing}
                        >
                            Save hours
                        </Button>
                    </div>
                )}
            </form>
        </Card>
    );
}
