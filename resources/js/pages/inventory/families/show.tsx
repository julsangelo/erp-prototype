import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import FamilyForm from '@/components/inventory/family-form';
import {
    FieldError,
    fieldStyle,
    numCell,
    PageHeader,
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
import { money, qty } from '@/lib/inventory-format';
import { index, update } from '@/routes/inventory/families';
import { store as storeAttribute } from '@/routes/inventory/families/attributes';
import { store as storeValue } from '@/routes/inventory/families/attributes/values';
import { store as storeVariants } from '@/routes/inventory/families/variants';
import {
    index as itemsIndex,
    show as showItem,
} from '@/routes/inventory/items';
import { show as showBom } from '@/routes/manufacturing/boms';
import type {
    FamilyAttribute,
    FamilyDetail,
    FamilyMatrix,
    FamilyOptions,
    FamilyVariant,
} from '@/types/inventory';

type Can = { manage: boolean; costs: boolean; bom: boolean };

export default function FamilyShow({
    family,
    attributes,
    matrix,
    variants,
    options,
    can,
}: {
    family: FamilyDetail;
    attributes: FamilyAttribute[];
    matrix: FamilyMatrix;
    variants: FamilyVariant[];
    options: FamilyOptions;
    can: Can;
}) {
    const [editing, setEditing] = useState(false);

    return (
        <AppLayout
            title={family.name}
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Items', href: itemsIndex().url },
                { label: 'Families', href: index().url },
                { label: family.name },
            ]}
        >
            <PageHeader
                title={family.name}
                subtitle={
                    <>
                        <span className="font-mono">{family.code}</span>
                        <StatusBadge tone="info" className="ml-2">
                            Variant family
                        </StatusBadge>
                        {family.status !== 'active' && (
                            <StatusBadge tone="muted" className="ml-2">
                                Archived
                            </StatusBadge>
                        )}
                        <span className="ml-2">
                            {variants.length} variant
                            {variants.length === 1 ? '' : 's'}
                            {attributes.length > 0 &&
                                ' by ' +
                                    attributes
                                        .map((a) => a.name.toLowerCase())
                                        .join(' and ')}
                        </span>
                    </>
                }
                actions={
                    <>
                        <Button asChild variant="outline" size="sm">
                            <Link href={index().url}>Back to families</Link>
                        </Button>
                        {can.manage && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setEditing((open) => !open)}
                            >
                                Edit family
                            </Button>
                        )}
                    </>
                }
            />

            {editing && can.manage && (
                <section
                    aria-label="Edit family"
                    className="grid gap-3 rounded-md border border-border p-4"
                >
                    <h2 className="text-base font-semibold">Edit family</h2>
                    <p className="text-xs text-muted-foreground">
                        Category and removal strategy reach every variant. Base
                        unit and tracking only reach variants without stock
                        movements.
                    </p>
                    <FamilyForm
                        family={family}
                        options={options}
                        action={() => update(family.id)}
                        submitLabel="Save family"
                        onDone={() => setEditing(false)}
                    />
                </section>
            )}

            <VariantsTable
                attributes={attributes}
                variants={variants}
                can={can}
            />

            <div className="grid gap-5 lg:grid-cols-2">
                <AttributesCard
                    family={family}
                    attributes={attributes}
                    canManage={can.manage}
                />
                <MatrixCard
                    family={family}
                    matrix={matrix}
                    canManage={can.manage}
                />
            </div>
        </AppLayout>
    );
}

function VariantsTable({
    attributes,
    variants,
    can,
}: {
    attributes: FamilyAttribute[];
    variants: FamilyVariant[];
    can: Can;
}) {
    const columns =
        5 + attributes.length + (can.bom ? 1 : 0) + (can.costs ? 1 : 0);

    return (
        <section
            aria-label="Variants"
            className="min-w-0 rounded-md border border-border"
        >
            <Table>
                <TableHeader className="bg-muted/60">
                    <TableRow>
                        <TableHead scope="col">SKU</TableHead>
                        <TableHead scope="col">Variant</TableHead>
                        {attributes.map((attribute) => (
                            <TableHead key={attribute.id} scope="col">
                                {attribute.name}
                            </TableHead>
                        ))}
                        <TableHead scope="col">Barcode</TableHead>
                        {can.bom && <TableHead scope="col">BOM</TableHead>}
                        {can.costs && (
                            <TableHead scope="col" className={numCell}>
                                Std cost (₱)
                            </TableHead>
                        )}
                        <TableHead scope="col" className={numCell}>
                            On hand
                        </TableHead>
                        <TableHead scope="col">Status</TableHead>
                    </TableRow>
                </TableHeader>
                <TableBody>
                    {variants.map((variant) => (
                        <TableRow key={variant.id}>
                            <TableCell className="font-mono text-xs">
                                <Link
                                    href={showItem(variant.id).url}
                                    className="hover:underline"
                                >
                                    {variant.sku}
                                </Link>
                            </TableCell>
                            <TableCell className="font-medium">
                                {variant.name}
                            </TableCell>
                            {attributes.map((attribute) => (
                                <TableCell key={attribute.id}>
                                    {variant.values['a' + attribute.id] ?? '—'}
                                </TableCell>
                            ))}
                            <TableCell className="font-mono text-xs">
                                {variant.barcode ?? '—'}
                            </TableCell>
                            {can.bom && (
                                <TableCell>
                                    {variant.bom ? (
                                        <Link
                                            href={showBom(variant.bom.id).url}
                                            className="hover:underline"
                                        >
                                            v{variant.bom.version}
                                        </Link>
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                            )}
                            {can.costs && (
                                <TableCell className={numCell}>
                                    {variant.standard_cost
                                        ? money(variant.standard_cost)
                                        : '—'}
                                </TableCell>
                            )}
                            <TableCell className={numCell}>
                                {qty(variant.on_hand)} {variant.base_uom}
                            </TableCell>
                            <TableCell>
                                <StatusBadge
                                    tone={
                                        variant.status === 'active'
                                            ? 'success'
                                            : 'muted'
                                    }
                                >
                                    {variant.status === 'active'
                                        ? 'Active'
                                        : 'Archived'}
                                </StatusBadge>
                            </TableCell>
                        </TableRow>
                    ))}
                    {variants.length === 0 && (
                        <TableRow>
                            <TableCell
                                colSpan={columns}
                                className="py-8 text-center text-muted-foreground"
                            >
                                No variants yet. Add attributes, then tick
                                combinations in the matrix.
                            </TableCell>
                        </TableRow>
                    )}
                </TableBody>
            </Table>
        </section>
    );
}

function AttributesCard({
    family,
    attributes,
    canManage,
}: {
    family: FamilyDetail;
    attributes: FamilyAttribute[];
    canManage: boolean;
}) {
    const attributeForm = useForm({ name: '' });

    function addAttribute(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        attributeForm.submit(storeAttribute(family.id), {
            preserveScroll: true,
            onSuccess: () => attributeForm.reset(),
        });
    }

    return (
        <section
            aria-label="Attributes"
            className="grid content-start gap-4 rounded-md border border-border p-4"
        >
            <h2 className="text-base font-semibold">Attributes</h2>
            {attributes.length === 0 && (
                <p className="text-sm text-muted-foreground">
                    No attributes yet. Add one such as Size or Pack.
                </p>
            )}
            {attributes.map((attribute) => (
                <AttributeBlock
                    key={attribute.id}
                    family={family}
                    attribute={attribute}
                    canManage={canManage}
                />
            ))}
            {canManage && (
                <form
                    onSubmit={addAttribute}
                    noValidate
                    className="grid gap-1.5 border-t border-border pt-4"
                >
                    <Label htmlFor="attribute-name">Add attribute</Label>
                    <div className="flex gap-2">
                        <Input
                            id="attribute-name"
                            value={attributeForm.data.name}
                            placeholder="e.g. Size"
                            aria-invalid={Boolean(attributeForm.errors.name)}
                            onChange={(event) =>
                                attributeForm.setData(
                                    'name',
                                    event.target.value,
                                )
                            }
                            className={fieldStyle}
                        />
                        <Button
                            type="submit"
                            size="sm"
                            className="h-10"
                            disabled={attributeForm.processing}
                        >
                            Add
                        </Button>
                    </div>
                    <FieldError message={attributeForm.errors.name} />
                </form>
            )}
            <p className="text-xs text-muted-foreground">
                Shared by every variant: category {family.category ?? 'none'},
                base unit {family.base_uom},{' '}
                {family.tracking_label.toLowerCase()} tracking,{' '}
                {family.removal_label}.
            </p>
        </section>
    );
}

function AttributeBlock({
    family,
    attribute,
    canManage,
}: {
    family: FamilyDetail;
    attribute: FamilyAttribute;
    canManage: boolean;
}) {
    const form = useForm({ value: '', code: '' });

    function add(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(
            storeValue({ family: family.id, attribute: attribute.id }),
            { preserveScroll: true, onSuccess: () => form.reset() },
        );
    }

    return (
        <div className="grid gap-2">
            <p className="text-sm font-medium">{attribute.name}</p>
            <ul className="flex flex-wrap gap-1.5">
                {attribute.values.map((value) => (
                    <li
                        key={value.id}
                        className="rounded-md border border-border px-2 py-1 text-xs"
                        title={'SKU code ' + value.code}
                    >
                        {value.value}
                        <span className="ml-1 font-mono text-muted-foreground">
                            {value.code}
                        </span>
                    </li>
                ))}
                {attribute.values.length === 0 && (
                    <li className="text-xs text-muted-foreground">
                        No values yet.
                    </li>
                )}
            </ul>
            {canManage && (
                <form onSubmit={add} noValidate className="grid gap-1">
                    <div className="flex gap-2">
                        <Label
                            htmlFor={'value-' + attribute.id}
                            className="sr-only"
                        >
                            New {attribute.name} value
                        </Label>
                        <Input
                            id={'value-' + attribute.id}
                            value={form.data.value}
                            placeholder="+ Value"
                            aria-invalid={Boolean(form.errors.value)}
                            onChange={(event) =>
                                form.setData('value', event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <Label
                            htmlFor={'code-' + attribute.id}
                            className="sr-only"
                        >
                            SKU code for the new {attribute.name} value
                        </Label>
                        <Input
                            id={'code-' + attribute.id}
                            value={form.data.code}
                            placeholder="SKU code"
                            maxLength={20}
                            aria-invalid={Boolean(form.errors.code)}
                            onChange={(event) =>
                                form.setData('code', event.target.value)
                            }
                            className={fieldStyle + ' max-w-32'}
                        />
                        <Button
                            type="submit"
                            size="sm"
                            variant="outline"
                            className="h-10"
                            disabled={form.processing}
                        >
                            Add
                        </Button>
                    </div>
                    <FieldError message={form.errors.value} />
                    <FieldError message={form.errors.code} />
                </form>
            )}
        </div>
    );
}

function MatrixCard({
    family,
    matrix,
    canManage,
}: {
    family: FamilyDetail;
    matrix: FamilyMatrix;
    canManage: boolean;
}) {
    const [ticked, setTicked] = useState<Record<string, number[]>>({});
    const form = useForm<{ combinations: number[][] }>({ combinations: [] });
    const count = Object.keys(ticked).length;
    const first = matrix.attributes[0];

    function toggle(ids: number[]) {
        const key = ids.join('-');

        setTicked((current) => {
            const next = { ...current };

            if (key in next) {
                delete next[key];
            } else {
                next[key] = ids;
            }

            return next;
        });
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform(() => ({ combinations: Object.values(ticked) }));
        form.submit(storeVariants(family.id), {
            preserveScroll: true,
            onSuccess: () => setTicked({}),
        });
    }

    const error = (form.errors as Record<string, string | undefined>)
        .combinations;

    return (
        <section
            aria-label="Create variants"
            className="grid content-start gap-4 rounded-md border border-border p-4"
        >
            <div className="grid gap-1">
                <h2 className="text-base font-semibold">Create variants</h2>
                <p className="text-sm text-muted-foreground">
                    Ticked combinations exist. Tick a new one to create its SKU.
                </p>
            </div>
            {matrix.rows.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    Add at least one value to every attribute to see the matrix.
                </p>
            ) : (
                <form onSubmit={submit} noValidate className="grid gap-3">
                    <div className="overflow-x-auto rounded-md border border-border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/60">
                                <tr>
                                    <th
                                        scope="col"
                                        className="px-3 py-2 text-left font-medium"
                                    >
                                        {first?.name}
                                    </th>
                                    {matrix.columns.map((column) => (
                                        <th
                                            key={column.label}
                                            scope="col"
                                            className="px-3 py-2 text-center font-medium"
                                        >
                                            {column.label}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {matrix.rows.map((row, r) => (
                                    <tr
                                        key={row.id}
                                        className="border-t border-border"
                                    >
                                        <th
                                            scope="row"
                                            className="px-3 py-2 text-left font-medium"
                                        >
                                            {row.label}
                                        </th>
                                        {matrix.cells[r].map((cell, c) => {
                                            const key = cell.ids.join('-');

                                            return (
                                                <td
                                                    key={key}
                                                    className="px-3 py-2 text-center"
                                                >
                                                    <input
                                                        type="checkbox"
                                                        aria-label={
                                                            row.label +
                                                            ' ' +
                                                            matrix.columns[c]
                                                                .label
                                                        }
                                                        className="size-4 accent-foreground"
                                                        checked={
                                                            cell.exists ||
                                                            key in ticked
                                                        }
                                                        disabled={
                                                            cell.exists ||
                                                            !canManage
                                                        }
                                                        onChange={() =>
                                                            toggle(cell.ids)
                                                        }
                                                    />
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                    <FieldError message={error} />
                    {canManage && (
                        <div className="flex items-center justify-between gap-3">
                            <p className="text-xs text-muted-foreground">
                                Each variant is a full item with its own SKU,
                                barcode, BOM, cost and stock.
                            </p>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={count === 0 || form.processing}
                            >
                                Create {count} new
                            </Button>
                        </div>
                    )}
                </form>
            )}
        </section>
    );
}
