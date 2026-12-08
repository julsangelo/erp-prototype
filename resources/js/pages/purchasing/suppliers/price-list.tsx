import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import StatusBadge from '@/components/status-badge';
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
import { archive, update } from '@/routes/purchasing/supplier-prices';
import { store } from '@/routes/purchasing/suppliers/prices';
import FieldError from '../field-error';
import { fieldStyle, formatDate } from '../format';

export type PriceRow = {
    id: number;
    item_id: number;
    item_label: string;
    supplier_sku: string | null;
    uom_id: number;
    uom_symbol: string;
    min_qty: string;
    unit_price: string;
    currency: string;
    valid_from: string;
    valid_to: string | null;
    lead_time_days: number | null;
    status: string;
    is_current: boolean;
};

export type PriceOptions = {
    items: {
        id: number;
        sku: string;
        name: string;
        base_uom_id: number;
        uoms: { id: number; symbol: string }[];
    }[];
    multiCurrency: boolean;
    currency: string;
};

type FormData = {
    item_id: string;
    supplier_sku: string;
    uom_id: string;
    min_qty: string;
    unit_price: string;
    currency: string;
    valid_from: string;
    valid_to: string;
    lead_time_days: string;
};

const selectStyle = 'w-full data-[size=default]:h-10 ' + fieldStyle;

function blankToNull(value: string): string | null {
    return value.trim() === '' ? null : value.trim();
}

export default function PriceList({
    supplierId,
    prices,
    options,
}: {
    supplierId: number;
    prices: PriceRow[];
    options: PriceOptions | null;
}) {
    const [editing, setEditing] = useState<PriceRow | 'new' | null>(null);
    const actions = useForm({});
    const canManage = options !== null;

    return (
        <section aria-labelledby="price-list" className="grid gap-3">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="grid gap-1">
                    <h2 id="price-list" className="text-[15px] font-semibold">
                        Price list
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        Price lists fill the PO unit price. The lowest valid
                        price for the quantity wins; an agreement beats the
                        list.
                    </p>
                </div>
                {canManage && editing === null && (
                    <Button
                        size="sm"
                        variant="outline"
                        onClick={() => setEditing('new')}
                    >
                        Add price
                    </Button>
                )}
            </div>

            {canManage && editing !== null && (
                <PriceForm
                    key={editing === 'new' ? 'new' : editing.id}
                    supplierId={supplierId}
                    price={editing === 'new' ? null : editing}
                    options={options}
                    onDone={() => setEditing(null)}
                />
            )}

            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">
                                Item / supplier code
                            </TableHead>
                            <TableHead scope="col">Unit</TableHead>
                            <TableHead scope="col" className="text-right">
                                MOQ
                            </TableHead>
                            <TableHead scope="col" className="text-right">
                                Price
                            </TableHead>
                            <TableHead scope="col">Valid</TableHead>
                            <TableHead scope="col">Lead time</TableHead>
                            {canManage && (
                                <TableHead scope="col">
                                    <span className="sr-only">Actions</span>
                                </TableHead>
                            )}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {prices.map((price) => (
                            <TableRow
                                key={price.id}
                                className={
                                    price.status === 'archived'
                                        ? 'text-muted-foreground'
                                        : undefined
                                }
                            >
                                <TableCell>
                                    {price.item_label}
                                    {price.supplier_sku && (
                                        <p className="text-xs text-muted-foreground">
                                            {price.supplier_sku}
                                        </p>
                                    )}
                                </TableCell>
                                <TableCell>{price.uom_symbol}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {price.min_qty}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {price.currency} {price.unit_price}
                                </TableCell>
                                <TableCell>
                                    <span className="whitespace-nowrap">
                                        {formatDate(price.valid_from)}
                                        {price.valid_to
                                            ? ' – ' + formatDate(price.valid_to)
                                            : ' onwards'}
                                    </span>{' '}
                                    {price.status === 'archived' ? (
                                        <StatusBadge tone="muted">
                                            Archived
                                        </StatusBadge>
                                    ) : (
                                        !price.is_current && (
                                            <StatusBadge tone="warning">
                                                Not in effect
                                            </StatusBadge>
                                        )
                                    )}
                                </TableCell>
                                <TableCell>
                                    {price.lead_time_days === null
                                        ? '—'
                                        : price.lead_time_days + ' d'}
                                </TableCell>
                                {canManage && (
                                    <TableCell>
                                        {price.status === 'active' && (
                                            <div className="flex gap-1">
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        setEditing(price)
                                                    }
                                                >
                                                    Edit
                                                </Button>
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    disabled={
                                                        actions.processing
                                                    }
                                                    onClick={() =>
                                                        actions.submit(
                                                            archive(price.id),
                                                            {
                                                                preserveScroll: true,
                                                            },
                                                        )
                                                    }
                                                >
                                                    Archive
                                                </Button>
                                            </div>
                                        )}
                                    </TableCell>
                                )}
                            </TableRow>
                        ))}
                        {prices.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={canManage ? 7 : 6}
                                    className="py-6 text-center text-muted-foreground"
                                >
                                    No prices yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
        </section>
    );
}

function PriceForm({
    supplierId,
    price,
    options,
    onDone,
}: {
    supplierId: number;
    price: PriceRow | null;
    options: PriceOptions;
    onDone: () => void;
}) {
    const form = useForm<FormData>({
        item_id: price ? String(price.item_id) : '',
        supplier_sku: price?.supplier_sku ?? '',
        uom_id: price ? String(price.uom_id) : '',
        min_qty: price?.min_qty ?? '0',
        unit_price: price?.unit_price ?? '',
        currency: price?.currency ?? options.currency,
        valid_from: price?.valid_from ?? new Date().toISOString().slice(0, 10),
        valid_to: price?.valid_to ?? '',
        lead_time_days:
            price?.lead_time_days === null || price === null
                ? ''
                : String(price.lead_time_days),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const item = options.items.find(
        (row) => String(row.id) === form.data.item_id,
    );

    function set(field: keyof FormData, value: string) {
        form.setData(field, value);
        form.clearErrors(field);
    }

    function pickItem(itemId: string) {
        const next = options.items.find((row) => String(row.id) === itemId);
        form.setData((data) => ({
            ...data,
            item_id: itemId,
            uom_id: next ? String(next.base_uom_id) : '',
        }));
        form.clearErrors('item_id', 'uom_id');
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            item_id: data.item_id === '' ? null : Number(data.item_id),
            supplier_sku: blankToNull(data.supplier_sku),
            uom_id: data.uom_id === '' ? null : Number(data.uom_id),
            min_qty: blankToNull(data.min_qty),
            unit_price: blankToNull(data.unit_price),
            currency: options.multiCurrency ? data.currency : 'PHP',
            valid_from: blankToNull(data.valid_from),
            valid_to: blankToNull(data.valid_to),
            lead_time_days: blankToNull(data.lead_time_days),
        }));
        form.submit(price ? update(price.id) : store(supplierId), {
            preserveScroll: true,
            onSuccess: onDone,
        });
    }

    function field(
        name: keyof FormData,
        label: string,
        props: { type?: string; inputMode?: 'decimal' | 'numeric' } = {},
    ) {
        return (
            <div className="grid content-start gap-1.5">
                <Label htmlFor={'price-' + name}>{label}</Label>
                <Input
                    id={'price-' + name}
                    type={props.type ?? 'text'}
                    inputMode={props.inputMode}
                    value={form.data[name]}
                    className={fieldStyle}
                    aria-invalid={Boolean(errors[name])}
                    onChange={(event) => set(name, event.target.value)}
                />
                <FieldError
                    id={'price-' + name + '-error'}
                    message={errors[name]}
                />
            </div>
        );
    }

    return (
        <form
            onSubmit={save}
            noValidate
            aria-label={price ? 'Edit price' : 'Add price'}
            className="grid gap-4 rounded-lg border border-border p-4 sm:grid-cols-3"
        >
            <div className="grid content-start gap-1.5 sm:col-span-2">
                <Label htmlFor="price-item_id">Item</Label>
                <Select value={form.data.item_id} onValueChange={pickItem}>
                    <SelectTrigger
                        id="price-item_id"
                        className={selectStyle}
                        aria-invalid={Boolean(errors.item_id)}
                    >
                        <SelectValue placeholder="Select item" />
                    </SelectTrigger>
                    <SelectContent position="popper">
                        {options.items.map((row) => (
                            <SelectItem key={row.id} value={String(row.id)}>
                                {row.sku} {row.name}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
                <FieldError id="price-item-error" message={errors.item_id} />
            </div>
            <div className="grid content-start gap-1.5">
                <Label htmlFor="price-uom_id">Unit</Label>
                <Select
                    value={form.data.uom_id}
                    disabled={!item}
                    onValueChange={(value) => set('uom_id', value)}
                >
                    <SelectTrigger
                        id="price-uom_id"
                        className={selectStyle}
                        aria-invalid={Boolean(errors.uom_id)}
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
                <FieldError id="price-uom-error" message={errors.uom_id} />
            </div>
            {field('supplier_sku', 'Supplier code')}
            {field('min_qty', 'Minimum quantity', { inputMode: 'decimal' })}
            {field('unit_price', 'Unit price', { inputMode: 'decimal' })}
            {options.multiCurrency && field('currency', 'Currency')}
            {field('valid_from', 'Valid from', { type: 'date' })}
            {field('valid_to', 'Valid to', { type: 'date' })}
            {field('lead_time_days', 'Lead time (days)', {
                inputMode: 'numeric',
            })}
            <div className="flex gap-2 sm:col-span-3">
                <Button type="submit" size="sm" disabled={form.processing}>
                    {price ? 'Save price' : 'Add price'}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={onDone}
                >
                    Cancel
                </Button>
            </div>
        </form>
    );
}
