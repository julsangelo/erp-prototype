import { Link, router, useForm, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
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
import {
    activate,
    index,
    newVersion,
    show,
    store,
    update,
} from '@/routes/manufacturing/boms';
import { create as createOrder } from '@/routes/manufacturing/orders';
import { bomStatusTones } from '@/types/manufacturing';
import type { BomDetail, BomOptions, BomRollUp } from '@/types/manufacturing';

type LineForm = {
    component_item_id: string;
    qty: string;
    uom_id: string;
    scrap_pct: string;
    consumption: string;
    is_phantom: boolean;
};

type BomForm = {
    item_id: string;
    output_qty: string;
    output_uom_id: string;
    effective_from: string;
    notes: string;
    change_note: string;
    lines: LineForm[];
    operations: { work_center_id: string; hours_per_batch: string }[];
    outputs: {
        item_id: string;
        qty: string;
        uom_id: string;
        cost_share_nrv: string;
    }[];
};

const emptyLine: LineForm = {
    component_item_id: '',
    qty: '',
    uom_id: '',
    scrap_pct: '0',
    consumption: 'manual',
    is_phantom: false,
};

export default function BomShow({
    bom,
    rollUp,
    versions,
    options,
    defaults,
    can,
}: {
    bom: BomDetail | null;
    rollUp: BomRollUp | null;
    versions: {
        id: number;
        version: number;
        status: string;
        status_label: string;
        effective_from: string | null;
        change_note: string | null;
    }[];
    options: BomOptions;
    defaults: { item_id: number | null };
    can: { manage: boolean; createOrder: boolean };
}) {
    const editable = can.manage && (bom === null || bom.status === 'draft');
    const [editing, setEditing] = useState(bom === null);
    const title = bom ? bom.item.name : 'New bill of materials';

    return (
        <AppLayout
            title={bom ? bom.code : 'New BOM'}
            breadcrumbs={[
                { label: 'Manufacturing' },
                { label: 'Bills of materials', href: index().url },
                { label: bom ? bom.code : 'New' },
            ]}
        >
            <PageHeader
                title={title}
                subtitle={
                    bom ? (
                        <>
                            <span className="font-mono">{bom.code}</span> · v
                            {bom.version} · output {bom.output_label} per batch
                            {bom.effective_label
                                ? ' · effective since ' + bom.effective_label
                                : ''}
                        </>
                    ) : (
                        'Components, operations and by-products of one product version.'
                    )
                }
                actions={
                    bom && (
                        <>
                            <StatusBadge
                                tone={bomStatusTones[bom.status] ?? 'muted'}
                            >
                                v{bom.version} · {bom.status_label}
                            </StatusBadge>
                            {editable && !editing && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setEditing(true)}
                                >
                                    Edit draft
                                </Button>
                            )}
                            {can.manage && bom.status !== 'draft' && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        router.post(newVersion(bom.id))
                                    }
                                >
                                    New version
                                </Button>
                            )}
                            {editable && !editing && (
                                <ConfirmButton
                                    label="Activate"
                                    title={'Activate v' + bom.version + '?'}
                                    description="The current active version is archived. New orders copy this version when they are released; running orders keep their copy."
                                    onConfirm={() =>
                                        router.post(activate(bom.id))
                                    }
                                />
                            )}
                            {can.createOrder && (
                                <Button asChild size="sm">
                                    <Link
                                        href={
                                            createOrder({
                                                query: { item: bom.item.id },
                                            }).url
                                        }
                                    >
                                        Create production order
                                    </Link>
                                </Button>
                            )}
                        </>
                    )
                }
            />
            <ActionErrors />
            <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_320px]">
                <div className="grid min-w-0 content-start gap-5">
                    {editing && editable ? (
                        <BomEditor
                            bom={bom}
                            options={options}
                            defaults={defaults}
                            onCancel={bom ? () => setEditing(false) : undefined}
                        />
                    ) : (
                        bom && <BomReadView bom={bom} />
                    )}
                </div>
                <aside className="grid content-start gap-5">
                    {rollUp && (
                        <Card title="Cost roll-up per batch">
                            <dl className="grid gap-2 text-sm">
                                <Row
                                    label="Materials"
                                    value={rollUp.materials}
                                />
                                <Row
                                    label={
                                        'Direct labour (' +
                                        rollUp.labour_hours +
                                        ' h)'
                                    }
                                    value={rollUp.labour}
                                />
                                <Row
                                    label="Overhead at normal capacity"
                                    value={rollUp.overhead}
                                />
                                {rollUp.byproducts !== '0.00' && (
                                    <Row
                                        label="By-products at NRV"
                                        value={'−' + rollUp.byproducts}
                                    />
                                )}
                                <Row
                                    label="Total"
                                    value={rollUp.total}
                                    strong
                                />
                                <Row
                                    label={'Per ' + rollUp.uom}
                                    value={rollUp.per_unit}
                                />
                            </dl>
                            <p className="text-xs text-muted-foreground">
                                Materials at current moving average cost
                                (sub-assemblies without stock use their own
                                roll-up). Abnormal waste is expensed, not added
                                here.
                            </p>
                        </Card>
                    )}
                    {versions.length > 0 && (
                        <Card title="Versions">
                            <ul className="grid gap-2 text-sm">
                                {versions.map((version) => (
                                    <li
                                        key={version.id}
                                        className="flex items-start justify-between gap-2"
                                    >
                                        <Link
                                            href={show(version.id).url}
                                            className="hover:underline"
                                            aria-current={
                                                version.id === bom?.id
                                                    ? 'page'
                                                    : undefined
                                            }
                                        >
                                            v{version.version} ·{' '}
                                            {version.status_label}
                                        </Link>
                                        <span className="text-right text-xs text-muted-foreground">
                                            {version.change_note ??
                                                (version.effective_from
                                                    ? 'since ' +
                                                      version.effective_from
                                                    : '')}
                                        </span>
                                    </li>
                                ))}
                            </ul>
                            <p className="text-xs text-muted-foreground">
                                Orders copy the active version when released, so
                                editing a BOM never changes orders already
                                running.
                            </p>
                        </Card>
                    )}
                </aside>
            </div>
        </AppLayout>
    );
}

function ActionErrors() {
    const errors = usePage().props.errors as Record<string, string>;
    const general = ['bom', 'lines', 'item_id'].filter((key) => errors[key]);

    if (general.length === 0) {
        return null;
    }

    return (
        <div
            role="alert"
            className="rounded-md border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
        >
            {general.map((key) => (
                <p key={key}>{errors[key]}</p>
            ))}
        </div>
    );
}

function Card({ title, children }: { title: string; children: ReactNode }) {
    return (
        <section className="grid gap-3 rounded-md border border-border p-4">
            <h2 className="text-base font-semibold">{title}</h2>
            {children}
        </section>
    );
}

function Row({
    label,
    value,
    strong,
}: {
    label: string;
    value: string;
    strong?: boolean;
}) {
    return (
        <div
            className={
                'flex justify-between gap-2' +
                (strong ? ' border-t border-border pt-2 font-semibold' : '')
            }
        >
            <dt className={strong ? '' : 'text-muted-foreground'}>{label}</dt>
            <dd className="tabular-nums">₱{money(value)}</dd>
        </div>
    );
}

function BomReadView({ bom }: { bom: BomDetail }) {
    const [open, setOpen] = useState(true);
    const hasChildren = bom.lines.some((line) => line.children.length > 0);

    return (
        <>
            <Card title="Components">
                {hasChildren && (
                    <div>
                        <Button
                            size="sm"
                            variant="outline"
                            aria-expanded={open}
                            onClick={() => setOpen(!open)}
                        >
                            {open
                                ? 'Collapse sub-assemblies'
                                : 'Expand sub-assemblies'}
                        </Button>
                    </div>
                )}
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Component</TableHead>
                                <TableHead scope="col">Class</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Qty per batch
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Scrap
                                </TableHead>
                                <TableHead scope="col">Consumption</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {bom.lines.map((line) => (
                                <Fragment key={line.id}>
                                    <TableRow>
                                        <TableCell>
                                            {line.children.length > 0 && (
                                                <span
                                                    aria-hidden="true"
                                                    className="mr-1"
                                                >
                                                    {open ? '▾' : '▸'}
                                                </span>
                                            )}
                                            {line.name}
                                            <span className="block text-xs text-muted-foreground">
                                                <span className="font-mono">
                                                    {line.sku}
                                                </span>
                                                {line.is_phantom &&
                                                    ' · phantom, exploded into its components'}
                                                {!line.is_phantom &&
                                                    line.sub_assembly &&
                                                    ' · own BOM, made in a child order'}
                                            </span>
                                        </TableCell>
                                        <TableCell>
                                            {line.class_label}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {line.qty} {line.uom_symbol}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {line.scrap_pct}%
                                        </TableCell>
                                        <TableCell>
                                            {line.consumption_label}
                                        </TableCell>
                                    </TableRow>
                                    {open &&
                                        line.children.map((child, position) => (
                                            <TableRow
                                                key={line.id + '-' + position}
                                                className="bg-muted/30"
                                            >
                                                <TableCell className="pl-8">
                                                    {child.name}
                                                    <span className="block font-mono text-xs text-muted-foreground">
                                                        {child.sku}
                                                    </span>
                                                </TableCell>
                                                <TableCell>
                                                    {child.class_label}
                                                </TableCell>
                                                <TableCell className={numCell}>
                                                    {child.qty}
                                                </TableCell>
                                                <TableCell className={numCell}>
                                                    {child.scrap_pct}
                                                </TableCell>
                                                <TableCell>
                                                    {child.consumption_label}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                </Fragment>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </Card>
            <Card title="Operations">
                {bom.operations.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No operations: no labour or overhead is applied.
                    </p>
                ) : (
                    <ul className="grid gap-1 text-sm">
                        {bom.operations.map((operation) => (
                            <li key={operation.id}>
                                <span className="font-mono text-xs">
                                    {operation.code}
                                </span>{' '}
                                {operation.name} · {operation.hours_per_batch} h
                                per batch
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            <Card title="By-products">
                {bom.outputs.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        None on this version. A by-product is received at net
                        realisable value and credited to the order.
                    </p>
                ) : (
                    <ul className="grid gap-1 text-sm">
                        {bom.outputs.map((output) => (
                            <li key={output.id}>
                                {output.name} · {output.qty} {output.uom_symbol}
                                {output.cost_share_nrv !== null &&
                                    ' · NRV ₱' + output.cost_share_nrv}
                            </li>
                        ))}
                    </ul>
                )}
            </Card>
            {bom.notes && (
                <Card title="Notes">
                    <p className="text-sm whitespace-pre-line">{bom.notes}</p>
                </Card>
            )}
        </>
    );
}

function BomEditor({
    bom,
    options,
    defaults,
    onCancel,
}: {
    bom: BomDetail | null;
    options: BomOptions;
    defaults: { item_id: number | null };
    onCancel?: () => void;
}) {
    const form = useForm<BomForm>({
        item_id: String(bom?.item.id ?? defaults.item_id ?? ''),
        output_qty: bom?.output_qty ?? '1',
        output_uom_id: String(bom?.output_uom_id ?? ''),
        effective_from: bom?.effective_from ?? '',
        notes: bom?.notes ?? '',
        change_note: bom?.change_note ?? '',
        lines: bom?.lines.map((line) => ({
            component_item_id: String(line.component_item_id),
            qty: line.qty,
            uom_id: String(line.uom_id),
            scrap_pct: line.scrap_pct,
            consumption: line.consumption,
            is_phantom: line.is_phantom,
        })) ?? [{ ...emptyLine }],
        operations:
            bom?.operations.map((operation) => ({
                work_center_id: String(operation.work_center_id),
                hours_per_batch: operation.hours_per_batch,
            })) ?? [],
        outputs:
            bom?.outputs.map((output) => ({
                item_id: String(output.item_id),
                qty: output.qty,
                uom_id: String(output.uom_id),
                cost_share_nrv: output.cost_share_nrv ?? '',
            })) ?? [],
    });
    const { data, setData } = form;
    const errors = form.errors as Record<string, string | undefined>;
    const itemOptions = options.items.map((item) => ({
        value: String(item.id),
        label: item.sku + ' · ' + item.name,
    }));
    const itemById = new Map(
        options.items.map((item) => [String(item.id), item]),
    );

    function uomOptions(itemId: string) {
        const category = itemById.get(itemId)?.uom_category_id;

        return options.uoms
            .filter(
                (uom) => category === undefined || uom.category_id === category,
            )
            .map((uom) => ({ value: String(uom.id), label: uom.symbol }));
    }

    function baseUom(itemId: string): string {
        return String(itemById.get(itemId)?.base_uom_id ?? '');
    }

    function setLine(position: number, patch: Partial<LineForm>) {
        setData(
            'lines',
            data.lines.map((line, index) =>
                index === position ? { ...line, ...patch } : line,
            ),
        );
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => {
            const payload: Record<string, unknown> = {
                ...values,
                effective_from: values.effective_from || null,
            };

            if (bom) {
                delete payload.item_id;
            }

            return payload;
        });
        form.submit(bom ? update(bom.id) : store(), { preserveScroll: true });
    }

    return (
        <form onSubmit={submit} className="grid gap-5" noValidate>
            <Card title="Product and output">
                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label htmlFor="item_id">Product</Label>
                        <SelectBox
                            id="item_id"
                            value={data.item_id}
                            disabled={bom !== null}
                            invalid={Boolean(errors.item_id)}
                            placeholder="Select the product"
                            options={itemOptions}
                            onChange={(value) => {
                                setData((current) => ({
                                    ...current,
                                    item_id: value,
                                    output_uom_id:
                                        current.output_uom_id || baseUom(value),
                                }));
                            }}
                        />
                        <FieldError message={errors.item_id} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="output_qty">Output per batch</Label>
                        <div className="flex gap-2">
                            <Input
                                id="output_qty"
                                inputMode="decimal"
                                value={data.output_qty}
                                onChange={(event) =>
                                    setData('output_qty', event.target.value)
                                }
                                aria-invalid={Boolean(errors.output_qty)}
                                className={fieldStyle}
                            />
                            <SelectBox
                                label="Output unit"
                                value={data.output_uom_id}
                                options={uomOptions(data.item_id)}
                                invalid={Boolean(errors.output_uom_id)}
                                onChange={(value) =>
                                    setData('output_uom_id', value)
                                }
                                className="w-28"
                            />
                        </div>
                        <FieldError
                            message={errors.output_qty ?? errors.output_uom_id}
                        />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="effective_from">Effective from</Label>
                        <Input
                            id="effective_from"
                            type="date"
                            value={data.effective_from}
                            onChange={(event) =>
                                setData('effective_from', event.target.value)
                            }
                            className={fieldStyle}
                        />
                    </div>
                    <div className="grid gap-1.5 sm:col-span-2">
                        <Label htmlFor="change_note">Change note</Label>
                        <Input
                            id="change_note"
                            value={data.change_note}
                            placeholder="e.g. sugar 520 → 480 kg"
                            onChange={(event) =>
                                setData('change_note', event.target.value)
                            }
                            className={fieldStyle}
                        />
                    </div>
                </div>
            </Card>

            <Card title="Components">
                <div className="grid gap-3">
                    {data.lines.map((line, position) => {
                        const prefix = 'lines.' + position + '.';

                        return (
                            <fieldset
                                key={position}
                                className="grid gap-2 rounded-md border border-border p-3 sm:grid-cols-[minmax(0,2fr)_110px_100px_90px_150px_auto]"
                            >
                                <legend className="sr-only">
                                    Component {position + 1}
                                </legend>
                                <div className="grid gap-1">
                                    <SelectBox
                                        label={'Component ' + (position + 1)}
                                        value={line.component_item_id}
                                        placeholder="Component"
                                        options={itemOptions}
                                        invalid={Boolean(
                                            errors[
                                                prefix + 'component_item_id'
                                            ],
                                        )}
                                        onChange={(value) =>
                                            setLine(position, {
                                                component_item_id: value,
                                                uom_id: baseUom(value),
                                            })
                                        }
                                    />
                                    <FieldError
                                        message={
                                            errors[prefix + 'component_item_id']
                                        }
                                    />
                                </div>
                                <div className="grid gap-1">
                                    <Input
                                        aria-label="Quantity per batch"
                                        inputMode="decimal"
                                        placeholder="Qty"
                                        value={line.qty}
                                        aria-invalid={Boolean(
                                            errors[prefix + 'qty'],
                                        )}
                                        onChange={(event) =>
                                            setLine(position, {
                                                qty: event.target.value,
                                            })
                                        }
                                        className={fieldStyle}
                                    />
                                    <FieldError
                                        message={errors[prefix + 'qty']}
                                    />
                                </div>
                                <SelectBox
                                    label="Unit"
                                    value={line.uom_id}
                                    options={uomOptions(line.component_item_id)}
                                    invalid={Boolean(errors[prefix + 'uom_id'])}
                                    onChange={(value) =>
                                        setLine(position, { uom_id: value })
                                    }
                                />
                                <div className="grid gap-1">
                                    <Input
                                        aria-label="Scrap %"
                                        inputMode="decimal"
                                        value={line.scrap_pct}
                                        aria-invalid={Boolean(
                                            errors[prefix + 'scrap_pct'],
                                        )}
                                        onChange={(event) =>
                                            setLine(position, {
                                                scrap_pct: event.target.value,
                                            })
                                        }
                                        className={fieldStyle}
                                    />
                                    <FieldError
                                        message={errors[prefix + 'scrap_pct']}
                                    />
                                </div>
                                <SelectBox
                                    label="Consumption"
                                    value={line.consumption}
                                    options={options.consumptions}
                                    onChange={(value) =>
                                        setLine(position, {
                                            consumption: value,
                                        })
                                    }
                                />
                                <div className="flex items-center gap-2">
                                    <label className="flex items-center gap-1 text-xs">
                                        <input
                                            type="checkbox"
                                            checked={line.is_phantom}
                                            onChange={(event) =>
                                                setLine(position, {
                                                    is_phantom:
                                                        event.target.checked,
                                                })
                                            }
                                        />
                                        Phantom
                                    </label>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        aria-label={
                                            'Remove component ' + (position + 1)
                                        }
                                        disabled={data.lines.length === 1}
                                        onClick={() =>
                                            setData(
                                                'lines',
                                                data.lines.filter(
                                                    (_, index) =>
                                                        index !== position,
                                                ),
                                            )
                                        }
                                    >
                                        ✕
                                    </Button>
                                </div>
                            </fieldset>
                        );
                    })}
                </div>
                <div>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            setData('lines', [...data.lines, { ...emptyLine }])
                        }
                    >
                        Add component
                    </Button>
                </div>
                <p className="text-xs text-muted-foreground">
                    Scrap % is added to the requirement. A component with its
                    own active BOM is made in a child order; tick Phantom to
                    explode it into its components instead.
                </p>
            </Card>

            <Card title="Operations">
                {data.operations.map((operation, position) => (
                    <div
                        key={position}
                        className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_140px_auto]"
                    >
                        <SelectBox
                            label={'Work center ' + (position + 1)}
                            value={operation.work_center_id}
                            placeholder="Work center"
                            invalid={Boolean(
                                errors[
                                    'operations.' + position + '.work_center_id'
                                ],
                            )}
                            options={options.workCenters.map((center) => ({
                                value: String(center.id),
                                label: center.code + ' · ' + center.name,
                            }))}
                            onChange={(value) =>
                                setData(
                                    'operations',
                                    data.operations.map((row, index) =>
                                        index === position
                                            ? { ...row, work_center_id: value }
                                            : row,
                                    ),
                                )
                            }
                        />
                        <Input
                            aria-label="Hours per batch"
                            inputMode="decimal"
                            placeholder="Hours per batch"
                            value={operation.hours_per_batch}
                            aria-invalid={Boolean(
                                errors[
                                    'operations.' +
                                        position +
                                        '.hours_per_batch'
                                ],
                            )}
                            onChange={(event) =>
                                setData(
                                    'operations',
                                    data.operations.map((row, index) =>
                                        index === position
                                            ? {
                                                  ...row,
                                                  hours_per_batch:
                                                      event.target.value,
                                              }
                                            : row,
                                    ),
                                )
                            }
                            className={fieldStyle}
                        />
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            aria-label={'Remove operation ' + (position + 1)}
                            onClick={() =>
                                setData(
                                    'operations',
                                    data.operations.filter(
                                        (_, index) => index !== position,
                                    ),
                                )
                            }
                        >
                            ✕
                        </Button>
                    </div>
                ))}
                <div>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={options.workCenters.length === 0}
                        onClick={() =>
                            setData('operations', [
                                ...data.operations,
                                { work_center_id: '', hours_per_batch: '' },
                            ])
                        }
                    >
                        Add operation
                    </Button>
                </div>
                <p className="text-xs text-muted-foreground">
                    Hours per batch × (cost + overhead per hour) of the work
                    center are applied to WIP from booked hours.
                </p>
            </Card>

            <Card title="By-products">
                {data.outputs.map((output, position) => (
                    <div
                        key={position}
                        className="grid gap-2 sm:grid-cols-[minmax(0,1fr)_110px_100px_120px_auto]"
                    >
                        <SelectBox
                            label={'By-product ' + (position + 1)}
                            value={output.item_id}
                            placeholder="By-product"
                            options={itemOptions}
                            invalid={Boolean(
                                errors['outputs.' + position + '.item_id'],
                            )}
                            onChange={(value) =>
                                setData(
                                    'outputs',
                                    data.outputs.map((row, index) =>
                                        index === position
                                            ? {
                                                  ...row,
                                                  item_id: value,
                                                  uom_id: baseUom(value),
                                              }
                                            : row,
                                    ),
                                )
                            }
                        />
                        <Input
                            aria-label="By-product quantity per batch"
                            inputMode="decimal"
                            placeholder="Qty"
                            value={output.qty}
                            onChange={(event) =>
                                setData(
                                    'outputs',
                                    data.outputs.map((row, index) =>
                                        index === position
                                            ? {
                                                  ...row,
                                                  qty: event.target.value,
                                              }
                                            : row,
                                    ),
                                )
                            }
                            className={fieldStyle}
                        />
                        <SelectBox
                            label="By-product unit"
                            value={output.uom_id}
                            options={uomOptions(output.item_id)}
                            onChange={(value) =>
                                setData(
                                    'outputs',
                                    data.outputs.map((row, index) =>
                                        index === position
                                            ? { ...row, uom_id: value }
                                            : row,
                                    ),
                                )
                            }
                        />
                        <Input
                            aria-label="Net realisable value per unit"
                            inputMode="decimal"
                            placeholder="NRV / unit"
                            value={output.cost_share_nrv}
                            onChange={(event) =>
                                setData(
                                    'outputs',
                                    data.outputs.map((row, index) =>
                                        index === position
                                            ? {
                                                  ...row,
                                                  cost_share_nrv:
                                                      event.target.value,
                                              }
                                            : row,
                                    ),
                                )
                            }
                            className={fieldStyle}
                        />
                        <Button
                            type="button"
                            size="sm"
                            variant="ghost"
                            aria-label={'Remove by-product ' + (position + 1)}
                            onClick={() =>
                                setData(
                                    'outputs',
                                    data.outputs.filter(
                                        (_, index) => index !== position,
                                    ),
                                )
                            }
                        >
                            ✕
                        </Button>
                    </div>
                ))}
                <div>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={() =>
                            setData('outputs', [
                                ...data.outputs,
                                {
                                    item_id: '',
                                    qty: '',
                                    uom_id: '',
                                    cost_share_nrv: '',
                                },
                            ])
                        }
                    >
                        Add by-product
                    </Button>
                </div>
            </Card>

            <div className="flex flex-wrap justify-end gap-2">
                {onCancel && (
                    <Button type="button" variant="outline" onClick={onCancel}>
                        Cancel
                    </Button>
                )}
                <Button type="submit" disabled={form.processing}>
                    {bom ? 'Save draft' : 'Create draft'}
                </Button>
            </div>
        </form>
    );
}
