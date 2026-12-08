import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    Card,
    CheckboxField,
    codeCell,
    SetupShell,
    tableHead,
} from '@/components/inventory/settings-nav';
import {
    FieldError,
    fieldStyle,
    numCell,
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
import {
    divide,
    formatDecimal,
    isZero,
    multiply,
    parseDecimal,
    roundTo,
} from '@/lib/decimal';
import type { Decimal } from '@/lib/decimal';
import {
    store as storeConversion,
    update as updateConversion,
} from '@/routes/inventory/conversions';
import {
    store as storeUnit,
    update as updateUnit,
} from '@/routes/inventory/uoms';

type Unit = {
    id: number;
    category_id: number;
    category: string;
    name: string;
    symbol: string;
    ratio: string;
    rounding_precision: number;
    is_reference: boolean;
    barcode: string | null;
    status: string;
    in_use: boolean;
};

type Conversion = {
    id: number;
    item_id: number;
    item: string;
    uom_id: number;
    uom: string;
    uom_symbol: string;
    factor: string;
    base_symbol: string;
    is_purchase: boolean;
    is_sales: boolean;
    barcode: string | null;
    in_use: boolean;
};

type ItemOption = {
    id: number;
    sku: string;
    name: string;
    base_uom_id: number;
};

type Props = {
    categories: { id: number; name: string }[];
    units: Unit[];
    conversions: Conversion[];
    items: ItemOption[];
};

function usedFor(conversion: Conversion) {
    const uses = [
        conversion.is_sales && 'Sales',
        conversion.is_purchase && 'Purchase',
    ].filter(Boolean);

    return uses.length > 0 ? uses.join(', ') : '—';
}

export default function Uoms({ categories, units, conversions, items }: Props) {
    const [unitEdit, setUnitEdit] = useState<Unit | 'new' | null>(null);
    const [conversionEdit, setConversionEdit] = useState<
        Conversion | 'new' | null
    >(null);

    return (
        <SetupShell
            title="Units of measure"
            current="uoms"
            subtitle="Unit categories, ratios and per-item packaging conversions."
        >
            <Card
                title="Units"
                labelledBy="units"
                description="Units convert only within their category. Base UoM on an item locks after its first move."
                actions={
                    <Button size="sm" onClick={() => setUnitEdit('new')}>
                        New unit
                    </Button>
                }
            >
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="units">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">Category</TableHead>
                                <TableHead scope="col">Name</TableHead>
                                <TableHead scope="col">Symbol</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Ratio to category base
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Rounding
                                </TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {units.map((unit) => (
                                <TableRow
                                    key={unit.id}
                                    data-state={
                                        unitEdit !== 'new' &&
                                        unitEdit?.id === unit.id
                                            ? 'selected'
                                            : undefined
                                    }
                                >
                                    <TableCell>{unit.category}</TableCell>
                                    <TableCell>
                                        <button
                                            type="button"
                                            className="font-medium hover:underline"
                                            onClick={() => setUnitEdit(unit)}
                                        >
                                            {unit.name}
                                        </button>
                                    </TableCell>
                                    <TableCell className={codeCell}>
                                        {unit.symbol}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {unit.ratio}
                                        {unit.is_reference && ' (base)'}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {unit.rounding_precision === 0
                                            ? '1'
                                            : (
                                                  0.1 ** unit.rounding_precision
                                              ).toFixed(
                                                  unit.rounding_precision,
                                              )}
                                    </TableCell>
                                    <TableCell>
                                        <span className="flex gap-1">
                                            {unit.is_reference && (
                                                <StatusBadge tone="info">
                                                    Base
                                                </StatusBadge>
                                            )}
                                            {unit.status !== 'active' && (
                                                <StatusBadge tone="muted">
                                                    Inactive
                                                </StatusBadge>
                                            )}
                                        </span>
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
                {unitEdit !== null && (
                    <UnitForm
                        key={unitEdit === 'new' ? 'new' : unitEdit.id}
                        unit={unitEdit === 'new' ? undefined : unitEdit}
                        categories={categories}
                        onDone={() => setUnitEdit(null)}
                    />
                )}
            </Card>

            <Card
                title="Item-specific conversions"
                labelledBy="conversions"
                description="Buy in drums or cases, stock in base units. Each conversion can carry its own barcode."
                actions={
                    <Button
                        size="sm"
                        disabled={items.length === 0}
                        onClick={() => setConversionEdit('new')}
                    >
                        Add conversion
                    </Button>
                }
            >
                <div className="rounded-md border border-border">
                    <Table aria-labelledby="conversions">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Unit</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Equals
                                </TableHead>
                                <TableHead scope="col">Used for</TableHead>
                                <TableHead scope="col">Barcode</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {conversions.map((conversion) => (
                                <TableRow key={conversion.id}>
                                    <TableCell>
                                        <button
                                            type="button"
                                            className="text-left hover:underline"
                                            onClick={() =>
                                                setConversionEdit(conversion)
                                            }
                                        >
                                            {conversion.item}
                                        </button>
                                    </TableCell>
                                    <TableCell>1 {conversion.uom}</TableCell>
                                    <TableCell className={numCell}>
                                        {conversion.factor}{' '}
                                        {conversion.base_symbol}
                                    </TableCell>
                                    <TableCell>{usedFor(conversion)}</TableCell>
                                    <TableCell className={codeCell}>
                                        {conversion.barcode ?? '—'}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {conversions.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No item conversions yet.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
                {conversionEdit !== null && (
                    <ConversionForm
                        key={
                            conversionEdit === 'new' ? 'new' : conversionEdit.id
                        }
                        conversion={
                            conversionEdit === 'new'
                                ? undefined
                                : conversionEdit
                        }
                        items={items}
                        units={units}
                        onDone={() => setConversionEdit(null)}
                    />
                )}
            </Card>

            <ConversionCheck
                items={items}
                units={units}
                conversions={conversions}
            />
        </SetupShell>
    );
}

function Field({
    id,
    label,
    value,
    onChange,
    error,
    disabled,
    inputMode,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    disabled?: boolean;
    inputMode?: 'decimal' | 'text';
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                value={value}
                disabled={disabled}
                inputMode={inputMode}
                aria-invalid={Boolean(error)}
                aria-describedby={error ? id + '-error' : undefined}
                onChange={(event) => onChange(event.target.value)}
                className={fieldStyle}
            />
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function UnitForm({
    unit,
    categories,
    onDone,
}: {
    unit?: Unit;
    categories: { id: number; name: string }[];
    onDone: () => void;
}) {
    const form = useForm({
        category_id: String(unit?.category_id ?? categories[0]?.id ?? ''),
        name: unit?.name ?? '',
        symbol: unit?.symbol ?? '',
        ratio: unit?.ratio ?? '1',
        rounding_precision: String(unit?.rounding_precision ?? 0),
        barcode: unit?.barcode ?? '',
        status: unit?.status ?? 'active',
    });

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            category_id: Number(data.category_id),
            rounding_precision: Number(data.rounding_precision),
        }));
        form.submit(unit ? updateUnit(unit.id) : storeUnit(), {
            preserveScroll: true,
            onSuccess: onDone,
        });
    }

    return (
        <form
            onSubmit={submit}
            noValidate
            aria-label={unit ? 'Edit unit ' + unit.symbol : 'New unit'}
            className="grid gap-4 rounded-md border border-border bg-muted/30 p-4"
        >
            <h3 className="text-sm font-semibold">
                {unit ? 'Edit ' + unit.name : 'New unit'}
            </h3>
            <div className="grid grid-cols-[repeat(auto-fit,minmax(170px,1fr))] gap-4">
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="unit-category">Category</Label>
                    <SelectBox
                        id="unit-category"
                        value={form.data.category_id}
                        disabled={Boolean(unit)}
                        onChange={(value) => form.setData('category_id', value)}
                        options={categories.map((category) => ({
                            value: String(category.id),
                            label: category.name,
                        }))}
                        invalid={Boolean(form.errors.category_id)}
                        className="h-10"
                    />
                    <FieldError message={form.errors.category_id} />
                </div>
                <Field
                    id="unit-name"
                    label="Name"
                    value={form.data.name}
                    onChange={(value) => form.setData('name', value)}
                    error={form.errors.name}
                />
                <Field
                    id="unit-symbol"
                    label="Symbol"
                    value={form.data.symbol}
                    onChange={(value) => form.setData('symbol', value)}
                    error={form.errors.symbol}
                />
                <Field
                    id="unit-ratio"
                    label="Ratio to category base"
                    inputMode="decimal"
                    value={form.data.ratio}
                    disabled={unit?.is_reference || unit?.in_use}
                    onChange={(value) => form.setData('ratio', value)}
                    error={form.errors.ratio}
                />
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="unit-precision">Decimals</Label>
                    <SelectBox
                        id="unit-precision"
                        value={form.data.rounding_precision}
                        disabled={unit?.in_use}
                        onChange={(value) =>
                            form.setData('rounding_precision', value)
                        }
                        options={[0, 1, 2, 3, 4].map((value) => ({
                            value: String(value),
                            label: String(value),
                        }))}
                        invalid={Boolean(form.errors.rounding_precision)}
                        className="h-10"
                    />
                    <FieldError message={form.errors.rounding_precision} />
                </div>
                <Field
                    id="unit-barcode"
                    label="Barcode"
                    value={form.data.barcode}
                    onChange={(value) => form.setData('barcode', value)}
                    error={form.errors.barcode}
                />
                {unit && (
                    <div className="grid content-start gap-1.5">
                        <Label htmlFor="unit-status">Status</Label>
                        <SelectBox
                            id="unit-status"
                            value={form.data.status}
                            onChange={(value) => form.setData('status', value)}
                            options={[
                                { value: 'active', label: 'Active' },
                                { value: 'archived', label: 'Inactive' },
                            ]}
                            invalid={Boolean(form.errors.status)}
                            className="h-10"
                        />
                        <FieldError message={form.errors.status} />
                    </div>
                )}
            </div>
            {unit?.in_use && (
                <p className="text-xs text-muted-foreground">
                    In use: the ratio and decimals are locked.
                </p>
            )}
            <div className="flex justify-end gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={onDone}
                >
                    Cancel
                </Button>
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save unit'}
                </Button>
            </div>
        </form>
    );
}

function ConversionForm({
    conversion,
    items,
    units,
    onDone,
}: {
    conversion?: Conversion;
    items: ItemOption[];
    units: Unit[];
    onDone: () => void;
}) {
    const form = useForm({
        item_id: String(conversion?.item_id ?? items[0]?.id ?? ''),
        uom_id: String(conversion?.uom_id ?? ''),
        factor_to_base: conversion?.factor ?? '',
        is_purchase: conversion?.is_purchase ?? false,
        is_sales: conversion?.is_sales ?? false,
        barcode: conversion?.barcode ?? '',
    });
    const item = items.find((row) => String(row.id) === form.data.item_id);
    const base = units.find((unit) => unit.id === item?.base_uom_id);

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            item_id: Number(data.item_id),
            uom_id: data.uom_id === '' ? null : Number(data.uom_id),
        }));
        form.submit(
            conversion ? updateConversion(conversion.id) : storeConversion(),
            { preserveScroll: true, onSuccess: onDone },
        );
    }

    return (
        <form
            onSubmit={submit}
            noValidate
            aria-label={conversion ? 'Edit conversion' : 'New conversion'}
            className="grid gap-4 rounded-md border border-border bg-muted/30 p-4"
        >
            <h3 className="text-sm font-semibold">
                {conversion
                    ? conversion.item + ' · 1 ' + conversion.uom
                    : 'New conversion'}
            </h3>
            <div className="grid grid-cols-[repeat(auto-fit,minmax(170px,1fr))] gap-4">
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="conversion-item">Item</Label>
                    <SelectBox
                        id="conversion-item"
                        value={form.data.item_id}
                        disabled={Boolean(conversion)}
                        onChange={(value) => form.setData('item_id', value)}
                        options={items.map((row) => ({
                            value: String(row.id),
                            label: row.sku + ' ' + row.name,
                        }))}
                        invalid={Boolean(form.errors.item_id)}
                        className="h-10"
                    />
                    <FieldError message={form.errors.item_id} />
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="conversion-unit">Unit</Label>
                    <SelectBox
                        id="conversion-unit"
                        value={form.data.uom_id}
                        disabled={Boolean(conversion)}
                        placeholder="Choose a unit"
                        onChange={(value) => form.setData('uom_id', value)}
                        options={units
                            .filter(
                                (unit) =>
                                    unit.status === 'active' &&
                                    unit.id !== item?.base_uom_id,
                            )
                            .map((unit) => ({
                                value: String(unit.id),
                                label: unit.name + ' (' + unit.symbol + ')',
                            }))}
                        invalid={Boolean(form.errors.uom_id)}
                        className="h-10"
                    />
                    <FieldError message={form.errors.uom_id} />
                </div>
                <Field
                    id="conversion-factor"
                    label={'Equals (' + (base?.symbol ?? 'base units') + ')'}
                    inputMode="decimal"
                    value={form.data.factor_to_base}
                    disabled={conversion?.in_use}
                    onChange={(value) => form.setData('factor_to_base', value)}
                    error={form.errors.factor_to_base}
                />
                <Field
                    id="conversion-barcode"
                    label="Barcode"
                    value={form.data.barcode}
                    onChange={(value) => form.setData('barcode', value)}
                    error={form.errors.barcode}
                />
            </div>
            <div className="flex flex-wrap gap-4">
                <CheckboxField
                    id="conversion-purchase"
                    label="Used for purchase"
                    checked={form.data.is_purchase}
                    onChange={(checked) => form.setData('is_purchase', checked)}
                />
                <CheckboxField
                    id="conversion-sales"
                    label="Used for sales"
                    checked={form.data.is_sales}
                    onChange={(checked) => form.setData('is_sales', checked)}
                />
            </div>
            {conversion?.in_use && (
                <p className="text-xs text-muted-foreground">
                    Used on stock documents: the factor is locked.
                </p>
            )}
            <div className="flex justify-end gap-2">
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    onClick={onDone}
                >
                    Cancel
                </Button>
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing ? 'Saving…' : 'Save conversion'}
                </Button>
            </div>
        </form>
    );
}

/**
 * Same rules as App\Inventory\UomConverter: item conversion first, else ratio ÷ base ratio (12 dp) within the
 * category; result rounded HALF_UP to the base unit's decimals; a rounded zero is refused.
 */
function convert(
    item: ItemOption,
    unitId: number,
    qtyText: string,
    units: Unit[],
    conversions: Conversion[],
): { ok: true; text: string } | { ok: false; text: string } {
    const base = units.find((unit) => unit.id === item.base_uom_id);
    const unit = units.find((row) => row.id === unitId);
    const qty = parseDecimal(qtyText);

    if (!base || !unit) {
        return { ok: false, text: 'Choose a unit.' };
    }

    if (qty === null) {
        return { ok: false, text: 'Enter a quantity.' };
    }

    let factor: Decimal | null;
    const conversion = conversions.find(
        (row) => row.item_id === item.id && row.uom_id === unit.id,
    );

    if (unit.id === base.id) {
        factor = { n: 1n, scale: 0 };
    } else if (conversion) {
        factor = parseDecimal(conversion.factor);
    } else if (unit.category_id === base.category_id) {
        const ratio = parseDecimal(unit.ratio);
        const baseRatio = parseDecimal(base.ratio);
        factor =
            ratio && baseRatio && !isZero(baseRatio)
                ? divide(ratio, baseRatio, 12)
                : null;
    } else {
        return {
            ok: false,
            text:
                unit.symbol +
                ' cannot be converted to ' +
                base.symbol +
                ': they measure different things. Add an item conversion first.',
        };
    }

    if (factor === null) {
        return { ok: false, text: 'This unit has no usable ratio.' };
    }

    const result = roundTo(multiply(qty, factor), base.rounding_precision);

    if (isZero(result)) {
        return {
            ok: false,
            text: 'Quantity is too small for ' + unit.symbol + '.',
        };
    }

    return { ok: true, text: formatDecimal(result) + ' ' + base.symbol };
}

function ConversionCheck({
    items,
    units,
    conversions,
}: {
    items: ItemOption[];
    units: Unit[];
    conversions: Conversion[];
}) {
    const [itemId, setItemId] = useState(String(items[0]?.id ?? ''));
    const [unitId, setUnitId] = useState('');
    const [qtyText, setQtyText] = useState('1');
    const item = items.find((row) => String(row.id) === itemId);
    const base = units.find((unit) => unit.id === item?.base_uom_id);
    const options = units.filter(
        (unit) =>
            unit.status === 'active' &&
            (unit.category_id === base?.category_id ||
                conversions.some(
                    (row) => row.item_id === item?.id && row.uom_id === unit.id,
                )),
    );
    const result =
        item && unitId !== ''
            ? convert(item, Number(unitId), qtyText, units, conversions)
            : null;

    return (
        <Card title="Check a conversion" labelledBy="conversion-check">
            <div className="grid grid-cols-[repeat(auto-fit,minmax(170px,1fr))] items-end gap-4">
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="check-qty">Quantity</Label>
                    <Input
                        id="check-qty"
                        inputMode="decimal"
                        value={qtyText}
                        onChange={(event) => setQtyText(event.target.value)}
                        className={fieldStyle}
                    />
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="check-item">Item</Label>
                    <SelectBox
                        id="check-item"
                        value={itemId}
                        onChange={(value) => {
                            setItemId(value);
                            setUnitId('');
                        }}
                        options={items.map((row) => ({
                            value: String(row.id),
                            label: row.sku + ' ' + row.name,
                        }))}
                        placeholder="Choose an item"
                        className="h-10"
                    />
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="check-unit">From</Label>
                    <SelectBox
                        id="check-unit"
                        value={unitId}
                        onChange={setUnitId}
                        options={options.map((unit) => ({
                            value: String(unit.id),
                            label: unit.name + ' (' + unit.symbol + ')',
                        }))}
                        placeholder="Choose a unit"
                        className="h-10"
                    />
                </div>
                <p
                    role="status"
                    aria-live="polite"
                    className={
                        result && !result.ok
                            ? 'text-sm text-destructive'
                            : 'text-lg font-semibold tabular-nums'
                    }
                >
                    {result ? (result.ok ? '= ' : '') + result.text : '—'}
                </p>
            </div>
            <p className="text-xs text-muted-foreground">
                Stored in the base unit with 4 decimals, then rounded to the
                unit precision, so 4.99998 pcs never appears.
            </p>
        </Card>
    );
}
