import { Link, useForm, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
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
import { index, show, store, update } from '@/routes/purchasing/landed-costs';
import type { LandedCostFormProps } from '@/types/landed-costs';

type LineRow = {
    stock_document_line_id: number;
    basis_weight: string;
    basis_volume: string;
};

type ChargeRow = {
    charge_type: string;
    supplier_id: string;
    description: string;
    currency: string;
    fx_rate: string;
    amount: string;
    treatment: string;
};

type Values = {
    split_method: string;
    posting_date: string;
    reference: string;
    notes: string;
    lines: LineRow[];
    charges: ChargeRow[];
};

const NO_SUPPLIER = 'none';
const ALL_ORDERS = 'all';
const decimalInput = fieldStyle + ' w-24 text-right tabular-nums';

export default function LandedCostForm({
    landedCost,
    kind,
    orderId,
    today,
    candidates,
    suppliers,
    chargeTypes,
    splitMethods,
    multiCurrency,
}: LandedCostFormProps) {
    const errors = usePage().props.errors as Record<string, string | undefined>;
    const [orderFilter, setOrderFilter] = useState(
        orderId === null ? ALL_ORDERS : String(orderId),
    );
    const form = useForm<Values>({
        split_method: landedCost?.split_method ?? 'value',
        posting_date: landedCost?.posting_date ?? today,
        reference: landedCost?.reference ?? '',
        notes: landedCost?.notes ?? '',
        lines: (landedCost?.lines ?? []).map((line) => ({
            stock_document_line_id: line.stock_document_line_id,
            basis_weight: line.basis_weight ?? '',
            basis_volume: line.basis_volume ?? '',
        })),
        charges: (landedCost?.charges ?? []).map((charge) => ({
            charge_type: charge.charge_type,
            supplier_id: String(charge.supplier_id ?? NO_SUPPLIER),
            description: charge.description ?? '',
            currency: charge.currency,
            fx_rate: charge.fx_rate ?? '',
            amount: charge.amount ?? '',
            treatment: charge.treatment,
        })),
    });
    const orders = useMemo(() => {
        const seen = new Map<number, string>();

        for (const candidate of candidates) {
            if (candidate.order) {
                seen.set(candidate.order.id, candidate.order.number);
            }
        }

        return [...seen.entries()].map(([id, number]) => ({
            value: String(id),
            label: number,
        }));
    }, [candidates]);
    const selected = new Set(
        form.data.lines.map((line) => line.stock_document_line_id),
    );
    const visible = candidates.filter(
        (candidate) =>
            selected.has(candidate.id) ||
            orderFilter === ALL_ORDERS ||
            String(candidate.order?.id) === orderFilter,
    );
    const noun = kind === 'import' ? 'import shipment' : 'landed cost';
    const title = landedCost ? landedCost.number : 'New ' + noun;
    const showValue = candidates.some((line) => line.value !== null);

    function toggle(id: number, on: boolean) {
        form.setData(
            'lines',
            on
                ? [
                      ...form.data.lines,
                      {
                          stock_document_line_id: id,
                          basis_weight: '',
                          basis_volume: '',
                      },
                  ]
                : form.data.lines.filter(
                      (line) => line.stock_document_line_id !== id,
                  ),
        );
    }

    function setLine(id: number, patch: Partial<LineRow>) {
        form.setData(
            'lines',
            form.data.lines.map((line) =>
                line.stock_document_line_id === id
                    ? { ...line, ...patch }
                    : line,
            ),
        );
    }

    function setCharge(position: number, patch: Partial<ChargeRow>) {
        form.setData(
            'charges',
            form.data.charges.map((charge, at) =>
                at === position ? { ...charge, ...patch } : charge,
            ),
        );
    }

    function addCharge() {
        form.setData('charges', [
            ...form.data.charges,
            {
                charge_type: 'freight',
                supplier_id: NO_SUPPLIER,
                description: '',
                currency: 'PHP',
                fx_rate: '',
                amount: '',
                treatment: 'cost',
            },
        ]);
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            ...values,
            ...(landedCost === null ? { kind } : {}),
            lines: values.lines.map((line) => ({
                stock_document_line_id: line.stock_document_line_id,
                basis_weight: line.basis_weight || null,
                basis_volume: line.basis_volume || null,
            })),
            charges: values.charges.map((charge) => ({
                ...charge,
                supplier_id:
                    charge.supplier_id === NO_SUPPLIER
                        ? null
                        : charge.supplier_id,
                currency: multiCurrency ? charge.currency : 'PHP',
                fx_rate:
                    multiCurrency && charge.currency !== 'PHP'
                        ? charge.fx_rate
                        : null,
                treatment:
                    charge.charge_type === 'import_vat'
                        ? 'input_vat'
                        : charge.treatment,
            })),
        }));
        form.submit(landedCost === null ? store() : update(landedCost.id), {
            preserveScroll: true,
        });
    }

    const supplierOptions = [
        { value: NO_SUPPLIER, label: 'Not set' },
        ...suppliers.map((supplier) => ({
            value: String(supplier.id),
            label: supplier.name,
        })),
    ];

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Import shipments', href: index().url },
                { label: title },
            ]}
        >
            <form onSubmit={save} noValidate className="grid max-w-6xl gap-6">
                <PageHeader
                    title={title}
                    subtitle="Pick the received lines, add the charges and choose how to split them. Saving makes a draft; someone else posts it."
                    actions={
                        <>
                            <Button asChild variant="outline" size="sm">
                                <Link
                                    href={
                                        landedCost
                                            ? show(landedCost.id).url
                                            : index().url
                                    }
                                >
                                    Back
                                </Link>
                            </Button>
                            <Button
                                type="submit"
                                size="sm"
                                disabled={form.processing}
                            >
                                Save draft
                            </Button>
                        </>
                    }
                />

                {(errors.document || errors.lines || errors.charges) && (
                    <p
                        role="alert"
                        className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                    >
                        {errors.document ?? errors.lines ?? errors.charges}
                    </p>
                )}

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="grid gap-1.5">
                        <Label htmlFor="split_method">Split by</Label>
                        <SelectBox
                            id="split_method"
                            value={form.data.split_method}
                            onChange={(value) =>
                                form.setData('split_method', value)
                            }
                            options={splitMethods}
                            invalid={Boolean(errors.split_method)}
                        />
                        <FieldError message={errors.split_method} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="posting_date">Posting date</Label>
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
                        <Label htmlFor="reference">
                            {kind === 'import'
                                ? 'Bill of lading / BOC entry no.'
                                : 'Reference'}
                        </Label>
                        <Input
                            id="reference"
                            className={fieldStyle}
                            maxLength={100}
                            value={form.data.reference}
                            aria-invalid={Boolean(errors.reference)}
                            onChange={(event) =>
                                form.setData('reference', event.target.value)
                            }
                        />
                        <FieldError message={errors.reference} />
                    </div>
                    <div className="grid gap-1.5">
                        <Label htmlFor="notes">Notes</Label>
                        <Input
                            id="notes"
                            className={fieldStyle}
                            maxLength={1000}
                            value={form.data.notes}
                            onChange={(event) =>
                                form.setData('notes', event.target.value)
                            }
                        />
                    </div>
                </div>

                <section aria-labelledby="lc-lines" className="grid gap-2">
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <h2 id="lc-lines" className="text-[15px] font-semibold">
                            Received lines that get the cost
                        </h2>
                        <div className="grid w-56 gap-1">
                            <Label htmlFor="order-filter">Purchase order</Label>
                            <SelectBox
                                id="order-filter"
                                value={orderFilter}
                                onChange={setOrderFilter}
                                options={[
                                    { value: ALL_ORDERS, label: 'All orders' },
                                    ...orders,
                                ]}
                            />
                        </div>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Posted goods receipt lines of purchase orders. A weight
                        or volume split needs that figure on every picked line;
                        items do not carry weight or volume yet, so type it from
                        the packing list.
                    </p>
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Use</TableHead>
                                    <TableHead scope="col">Receipt</TableHead>
                                    <TableHead scope="col">Order</TableHead>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Qty
                                    </TableHead>
                                    {showValue && (
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Value (₱)
                                        </TableHead>
                                    )}
                                    <TableHead scope="col">Weight</TableHead>
                                    <TableHead scope="col">Volume</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {visible.map((line) => {
                                    const at = form.data.lines.findIndex(
                                        (item) =>
                                            item.stock_document_line_id ===
                                            line.id,
                                    );
                                    const row = form.data.lines[at];

                                    return (
                                        <TableRow key={line.id}>
                                            <TableCell>
                                                <input
                                                    type="checkbox"
                                                    className="size-4"
                                                    aria-label={
                                                        'Use ' +
                                                        line.receipt +
                                                        ', ' +
                                                        line.item
                                                    }
                                                    checked={at >= 0}
                                                    onChange={(event) =>
                                                        toggle(
                                                            line.id,
                                                            event.target
                                                                .checked,
                                                        )
                                                    }
                                                />
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {line.receipt}
                                            </TableCell>
                                            <TableCell className="tabular-nums">
                                                {line.order?.number ?? '—'}
                                            </TableCell>
                                            <TableCell className="min-w-48">
                                                {line.item}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.qty} {line.unit}
                                            </TableCell>
                                            {showValue && (
                                                <TableCell className={numCell}>
                                                    {line.value}
                                                </TableCell>
                                            )}
                                            <TableCell className="align-top">
                                                {row && (
                                                    <>
                                                        <Input
                                                            inputMode="decimal"
                                                            aria-label={
                                                                'Weight of ' +
                                                                line.receipt
                                                            }
                                                            className={
                                                                decimalInput
                                                            }
                                                            value={
                                                                row.basis_weight
                                                            }
                                                            onChange={(event) =>
                                                                setLine(
                                                                    line.id,
                                                                    {
                                                                        basis_weight:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                        <FieldError
                                                            message={
                                                                errors[
                                                                    'lines.' +
                                                                        at +
                                                                        '.basis_weight'
                                                                ]
                                                            }
                                                        />
                                                    </>
                                                )}
                                            </TableCell>
                                            <TableCell className="align-top">
                                                {row && (
                                                    <>
                                                        <Input
                                                            inputMode="decimal"
                                                            aria-label={
                                                                'Volume of ' +
                                                                line.receipt
                                                            }
                                                            className={
                                                                decimalInput
                                                            }
                                                            value={
                                                                row.basis_volume
                                                            }
                                                            onChange={(event) =>
                                                                setLine(
                                                                    line.id,
                                                                    {
                                                                        basis_volume:
                                                                            event
                                                                                .target
                                                                                .value,
                                                                    },
                                                                )
                                                            }
                                                        />
                                                        <FieldError
                                                            message={
                                                                errors[
                                                                    'lines.' +
                                                                        at +
                                                                        '.basis_volume'
                                                                ]
                                                            }
                                                        />
                                                    </>
                                                )}
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                                {visible.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={8}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No posted receipt lines of purchase
                                            orders to pick yet.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                </section>

                <section aria-labelledby="lc-charges" className="grid gap-2">
                    <div className="flex items-center justify-between gap-3">
                        <h2
                            id="lc-charges"
                            className="text-[15px] font-semibold"
                        >
                            Charges
                        </h2>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={addCharge}
                        >
                            Add charge
                        </Button>
                    </div>
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Charge</TableHead>
                                    <TableHead scope="col">Paid to</TableHead>
                                    <TableHead scope="col">Note</TableHead>
                                    {multiCurrency && (
                                        <>
                                            <TableHead scope="col">
                                                Currency
                                            </TableHead>
                                            <TableHead scope="col">
                                                Rate (₱)
                                            </TableHead>
                                        </>
                                    )}
                                    <TableHead scope="col">Amount</TableHead>
                                    <TableHead scope="col">Treatment</TableHead>
                                    <TableHead scope="col">
                                        <span className="sr-only">Remove</span>
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {form.data.charges.map((charge, position) => (
                                    <ChargeFields
                                        key={position}
                                        position={position}
                                        charge={charge}
                                        errors={errors}
                                        multiCurrency={multiCurrency}
                                        chargeTypes={chargeTypes}
                                        supplierOptions={supplierOptions}
                                        onChange={(patch) =>
                                            setCharge(position, patch)
                                        }
                                        onRemove={() =>
                                            form.setData(
                                                'charges',
                                                form.data.charges.filter(
                                                    (_, at) => at !== position,
                                                ),
                                            )
                                        }
                                    />
                                ))}
                                {form.data.charges.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={multiCurrency ? 8 : 6}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No charges yet. Add freight,
                                            insurance, duty, brokerage and so
                                            on.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Cost charges are added to what the received stock cost.
                        VAT on importation is always input VAT and never goes
                        into stock.
                    </p>
                </section>
            </form>
        </AppLayout>
    );
}

function ChargeFields({
    position,
    charge,
    errors,
    multiCurrency,
    chargeTypes,
    supplierOptions,
    onChange,
    onRemove,
}: {
    position: number;
    charge: ChargeRow;
    errors: Record<string, string | undefined>;
    multiCurrency: boolean;
    chargeTypes: { value: string; label: string }[];
    supplierOptions: { value: string; label: string }[];
    onChange: (patch: Partial<ChargeRow>) => void;
    onRemove: () => void;
}) {
    const field = (name: string) => errors['charges.' + position + '.' + name];
    const vat = charge.charge_type === 'import_vat';
    const n = position + 1;

    return (
        <TableRow>
            <TableCell className="min-w-44 align-top">
                <SelectBox
                    value={charge.charge_type}
                    onChange={(value) =>
                        onChange({
                            charge_type: value,
                            treatment:
                                value === 'import_vat'
                                    ? 'input_vat'
                                    : charge.treatment,
                        })
                    }
                    options={chargeTypes}
                    label={'Charge type ' + n}
                />
            </TableCell>
            <TableCell className="min-w-44 align-top">
                <SelectBox
                    value={charge.supplier_id}
                    onChange={(value) => onChange({ supplier_id: value })}
                    options={supplierOptions}
                    label={'Paid to ' + n}
                />
            </TableCell>
            <TableCell className="align-top">
                <Input
                    aria-label={'Note ' + n}
                    className={fieldStyle + ' min-w-32'}
                    maxLength={200}
                    value={charge.description}
                    onChange={(event) =>
                        onChange({ description: event.target.value })
                    }
                />
            </TableCell>
            {multiCurrency && (
                <>
                    <TableCell className="align-top">
                        <Input
                            aria-label={'Currency ' + n}
                            className={fieldStyle + ' w-20 uppercase'}
                            maxLength={3}
                            value={charge.currency}
                            onChange={(event) =>
                                onChange({
                                    currency: event.target.value.toUpperCase(),
                                })
                            }
                        />
                        <FieldError message={field('currency')} />
                    </TableCell>
                    <TableCell className="align-top">
                        {charge.currency !== 'PHP' && (
                            <>
                                <Input
                                    inputMode="decimal"
                                    aria-label={'Rate ' + n}
                                    className={decimalInput}
                                    value={charge.fx_rate}
                                    onChange={(event) =>
                                        onChange({
                                            fx_rate: event.target.value,
                                        })
                                    }
                                />
                                <FieldError message={field('fx_rate')} />
                            </>
                        )}
                    </TableCell>
                </>
            )}
            <TableCell className="align-top">
                <Input
                    inputMode="decimal"
                    aria-label={'Amount ' + n}
                    className={fieldStyle + ' w-32 text-right tabular-nums'}
                    value={charge.amount}
                    aria-invalid={Boolean(field('amount'))}
                    onChange={(event) =>
                        onChange({ amount: event.target.value })
                    }
                />
                <FieldError message={field('amount')} />
            </TableCell>
            <TableCell className="min-w-36 align-top">
                <SelectBox
                    value={vat ? 'input_vat' : charge.treatment}
                    disabled={vat}
                    onChange={(value) => onChange({ treatment: value })}
                    options={[
                        { value: 'cost', label: 'Cost' },
                        { value: 'input_vat', label: 'Input VAT' },
                    ]}
                    label={'Treatment ' + n}
                />
            </TableCell>
            <TableCell className="align-top">
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={onRemove}
                >
                    Remove
                </Button>
            </TableCell>
        </TableRow>
    );
}
