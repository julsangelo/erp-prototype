import { Link, router, useForm } from '@inertiajs/react';
import type { ReactNode, SubmitEvent } from 'react';
import {
    FieldError,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import {
    currencySymbol,
    InfoCard,
    Total,
} from '@/components/purchasing/invoice-parts';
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
import { formatDecimal, roundTo } from '@/lib/decimal';
import type { Decimal } from '@/lib/decimal';
import { dayMonth, previewTotals } from '@/lib/purchase-orders';
import {
    create,
    index,
    show,
    store,
    update,
} from '@/routes/purchasing/invoices';
import type { SupplierInvoiceFormProps } from '@/types/supplier-invoices';
import { fieldStyle } from '../format';

type InvoiceForm = {
    supplier_invoice_no: string;
    invoice_date: string;
    due_date: string;
    fx_rate: string;
    notes: string;
    action: 'draft' | 'match';
    lines: {
        purchase_order_line_id: number;
        qty: string;
        unit_price: string;
    }[];
};

const money = (value: Decimal) => formatDecimal(roundTo(value, 2));

export default function SupplierInvoiceFormPage(
    props: SupplierInvoiceFormProps,
) {
    if (props.supplier === null) {
        return <PickOrder orders={props.pickableOrders} />;
    }

    return <InvoiceEditor {...props} />;
}

function InvoiceEditor({
    invoice,
    supplier,
    currency,
    fx_rate,
    multiCurrency,
    orders,
    lines,
    addableOrders,
    defaults,
    settings,
    canViewPrices,
}: SupplierInvoiceFormProps) {
    const form = useForm<InvoiceForm>({
        supplier_invoice_no: invoice?.supplier_invoice_no ?? '',
        invoice_date: invoice?.invoice_date ?? defaults.invoice_date,
        due_date: invoice?.due_date ?? '',
        fx_rate: invoice?.fx_rate ?? fx_rate ?? '1',
        notes: invoice?.notes ?? '',
        action: 'match',
        lines: lines.map((line) => ({
            purchase_order_line_id: line.purchase_order_line_id,
            qty: line.qty,
            unit_price: line.unit_price,
        })),
    });
    const errors = form.errors as Record<string, string | undefined>;
    const symbol = currencySymbol(currency);
    const totals = previewTotals(
        form.data.lines.map((row, position) => ({
            qty: row.qty,
            unit_price: row.unit_price,
            vat_type: lines[position]?.vat_type ?? 'vatable',
            ewt_rate: lines[position]?.ewt_rate ?? '',
        })),
        settings,
    );

    function setLine(
        position: number,
        key: 'qty' | 'unit_price',
        value: string,
    ) {
        form.setData(
            'lines',
            form.data.lines.map((row, index) =>
                index === position ? { ...row, [key]: value } : row,
            ),
        );
    }

    function submit(action: 'draft' | 'match') {
        form.transform((data) => ({ ...data, action }));
        form.submit(invoice === null ? store() : update(invoice.id), {
            preserveScroll: true,
        });
    }

    function onSubmit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        submit('match');
    }

    function addOrder(id: string) {
        router.get(
            create({
                query: {
                    orders: [...orders.map((order) => order.id), Number(id)],
                },
            }).url,
        );
    }

    const title =
        invoice === null ? 'Record supplier invoice' : 'Edit ' + invoice.number;

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Supplier invoices', href: index().url },
                ...(invoice
                    ? [{ label: invoice.number, href: show(invoice.id).url }]
                    : []),
                { label: invoice === null ? 'New' : 'Edit' },
            ]}
        >
            <PageHeader
                title={title}
                subtitle={
                    supplier?.name +
                    ' · ' +
                    supplier?.match_mode +
                    ' matching · ' +
                    orders.map((order) => order.number).join(', ')
                }
            />

            <form onSubmit={onSubmit} className="grid gap-6" noValidate>
                <div className="grid gap-4 lg:grid-cols-[2fr_1fr]">
                    <InfoCard title="Supplier's invoice">
                        <div className="grid gap-3 sm:grid-cols-2">
                            <Field
                                id="supplier_invoice_no"
                                label="Supplier invoice no."
                                error={errors.supplier_invoice_no}
                            >
                                <Input
                                    id="supplier_invoice_no"
                                    value={form.data.supplier_invoice_no}
                                    onChange={(event) =>
                                        form.setData(
                                            'supplier_invoice_no',
                                            event.target.value,
                                        )
                                    }
                                    maxLength={60}
                                    required
                                    aria-invalid={
                                        errors.supplier_invoice_no
                                            ? true
                                            : undefined
                                    }
                                    className={fieldStyle}
                                />
                            </Field>
                            <Field
                                id="invoice_date"
                                label="Invoice date"
                                error={errors.invoice_date}
                            >
                                <Input
                                    id="invoice_date"
                                    type="date"
                                    value={form.data.invoice_date}
                                    onChange={(event) =>
                                        form.setData(
                                            'invoice_date',
                                            event.target.value,
                                        )
                                    }
                                    required
                                    className={fieldStyle}
                                />
                            </Field>
                            <Field
                                id="due_date"
                                label={
                                    'Due date (blank = ' +
                                    supplier?.payment_terms_days +
                                    ' days terms)'
                                }
                                error={errors.due_date}
                            >
                                <Input
                                    id="due_date"
                                    type="date"
                                    value={form.data.due_date}
                                    onChange={(event) =>
                                        form.setData(
                                            'due_date',
                                            event.target.value,
                                        )
                                    }
                                    className={fieldStyle}
                                />
                            </Field>
                            {currency !== 'PHP' && (
                                <Field
                                    id="fx_rate"
                                    label={'FX rate (₱ per ' + currency + ')'}
                                    error={errors.fx_rate}
                                >
                                    <Input
                                        id="fx_rate"
                                        inputMode="decimal"
                                        value={form.data.fx_rate}
                                        onChange={(event) =>
                                            form.setData(
                                                'fx_rate',
                                                event.target.value,
                                            )
                                        }
                                        disabled={!multiCurrency}
                                        className={fieldStyle}
                                    />
                                </Field>
                            )}
                            <div className="sm:col-span-2">
                                <Field
                                    id="notes"
                                    label="Notes"
                                    error={errors.notes}
                                >
                                    <Input
                                        id="notes"
                                        value={form.data.notes}
                                        onChange={(event) =>
                                            form.setData(
                                                'notes',
                                                event.target.value,
                                            )
                                        }
                                        maxLength={1000}
                                        className={fieldStyle}
                                    />
                                </Field>
                            </div>
                        </div>
                    </InfoCard>
                    <InfoCard title="Totals (preview)">
                        <dl className="grid gap-1.5 text-sm">
                            <Total label="Net of VAT" symbol={symbol}>
                                {money(totals.base)}
                            </Total>
                            <Total label="VAT 12%" symbol={symbol}>
                                {money(totals.vat)}
                            </Total>
                            <Total
                                label="Total incl. VAT"
                                symbol={symbol}
                                strong
                            >
                                {money(totals.total)}
                            </Total>
                            {settings.ewt_enabled && (
                                <Total label="Less EWT" symbol={symbol} minus>
                                    {money(totals.ewt)}
                                </Total>
                            )}
                            <Total label="Net payable" symbol={symbol} strong>
                                {money(totals.net_payable)}
                            </Total>
                        </dl>
                        <p className="text-xs text-muted-foreground">
                            Enter what the paper invoice says. Saving matches it
                            against the PO and the receipts; within tolerance it
                            is ready to post.
                        </p>
                    </InfoCard>
                </div>

                <section aria-label="Invoice lines" className="grid gap-2">
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        <h2 className="text-[15px] font-semibold">
                            Lines from the purchase order
                        </h2>
                        {invoice === null && addableOrders.length > 0 && (
                            <div className="w-72">
                                <SelectBox
                                    label="Add another PO of this supplier"
                                    placeholder="Add another PO of this supplier"
                                    value=""
                                    options={addableOrders.map((order) => ({
                                        value: String(order.id),
                                        label:
                                            order.number +
                                            ' · ' +
                                            dayMonth(order.order_date),
                                    }))}
                                    onChange={addOrder}
                                />
                            </div>
                        )}
                    </div>
                    {errors.lines && (
                        <p role="alert" className="text-sm text-destructive">
                            {errors.lines}
                        </p>
                    )}
                    <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">PO line</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Ordered
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Received
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        On other invoices
                                    </TableHead>
                                    {canViewPrices && (
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            PO price
                                        </TableHead>
                                    )}
                                    <TableHead scope="col" className="w-36">
                                        Billed qty
                                    </TableHead>
                                    <TableHead scope="col" className="w-40">
                                        Billed unit price
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {lines.map((line, position) => {
                                    const row = form.data.lines[position];
                                    const qtyError =
                                        errors['lines.' + position + '.qty'] ??
                                        errors[
                                            'lines.' +
                                                position +
                                                '.purchase_order_line_id'
                                        ];
                                    const priceError =
                                        errors[
                                            'lines.' + position + '.unit_price'
                                        ];

                                    return (
                                        <TableRow
                                            key={line.purchase_order_line_id}
                                        >
                                            <TableCell>
                                                <span className="block font-medium">
                                                    {line.label}
                                                </span>
                                                <span className="text-xs text-muted-foreground tabular-nums">
                                                    {line.order_number} · line{' '}
                                                    {line.line_no}
                                                </span>
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.qty_ordered} {line.unit}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.qty_received}
                                            </TableCell>
                                            <TableCell className={numCell}>
                                                {line.qty_invoiced}
                                            </TableCell>
                                            {canViewPrices && (
                                                <TableCell className={numCell}>
                                                    {line.po_price ?? '—'}
                                                </TableCell>
                                            )}
                                            <TableCell>
                                                <Label
                                                    htmlFor={'qty-' + position}
                                                    className="sr-only"
                                                >
                                                    Billed qty of {line.label}
                                                </Label>
                                                <Input
                                                    id={'qty-' + position}
                                                    inputMode="decimal"
                                                    value={row?.qty ?? ''}
                                                    onChange={(event) =>
                                                        setLine(
                                                            position,
                                                            'qty',
                                                            event.target.value,
                                                        )
                                                    }
                                                    aria-invalid={
                                                        qtyError
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        'qty-' +
                                                        position +
                                                        '-error'
                                                    }
                                                    className={
                                                        fieldStyle +
                                                        ' text-right'
                                                    }
                                                />
                                                <FieldError
                                                    id={
                                                        'qty-' +
                                                        position +
                                                        '-error'
                                                    }
                                                    message={qtyError}
                                                />
                                            </TableCell>
                                            <TableCell>
                                                <Label
                                                    htmlFor={
                                                        'price-' + position
                                                    }
                                                    className="sr-only"
                                                >
                                                    Billed unit price of{' '}
                                                    {line.label}
                                                </Label>
                                                <Input
                                                    id={'price-' + position}
                                                    inputMode="decimal"
                                                    value={
                                                        row?.unit_price ?? ''
                                                    }
                                                    onChange={(event) =>
                                                        setLine(
                                                            position,
                                                            'unit_price',
                                                            event.target.value,
                                                        )
                                                    }
                                                    aria-invalid={
                                                        priceError
                                                            ? true
                                                            : undefined
                                                    }
                                                    aria-describedby={
                                                        'price-' +
                                                        position +
                                                        '-error'
                                                    }
                                                    className={
                                                        fieldStyle +
                                                        ' text-right'
                                                    }
                                                />
                                                <FieldError
                                                    id={
                                                        'price-' +
                                                        position +
                                                        '-error'
                                                    }
                                                    message={priceError}
                                                />
                                            </TableCell>
                                        </TableRow>
                                    );
                                })}
                            </TableBody>
                        </Table>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Lines left at 0 are not on this invoice. VAT and EWT
                        come from the purchase order line.
                    </p>
                </section>

                <div className="flex flex-wrap justify-end gap-2">
                    <Button asChild variant="ghost">
                        <Link
                            href={
                                invoice === null
                                    ? index().url
                                    : show(invoice.id).url
                            }
                        >
                            Back
                        </Link>
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={form.processing}
                        onClick={() => submit('draft')}
                    >
                        Save draft
                    </Button>
                    <Button type="submit" disabled={form.processing}>
                        Save and match
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}

function PickOrder({
    orders,
}: {
    orders: SupplierInvoiceFormProps['pickableOrders'];
}) {
    return (
        <AppLayout
            title="Record supplier invoice"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Supplier invoices', href: index().url },
                { label: 'New' },
            ]}
        >
            <PageHeader
                title="Record supplier invoice"
                subtitle="Start from the purchase order the supplier billed. You can add more orders of the same supplier next."
            />
            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">PO</TableHead>
                            <TableHead scope="col">Supplier</TableHead>
                            <TableHead scope="col">Ordered</TableHead>
                            <TableHead scope="col">
                                <span className="sr-only">Action</span>
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {orders.map((order) => (
                            <TableRow key={order.id}>
                                <TableCell className="font-medium tabular-nums">
                                    {order.number}
                                </TableCell>
                                <TableCell>{order.supplier}</TableCell>
                                <TableCell className="tabular-nums">
                                    {dayMonth(order.order_date)}
                                </TableCell>
                                <TableCell className="text-right">
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={
                                                create({
                                                    query: {
                                                        orders: [order.id],
                                                    },
                                                }).url
                                            }
                                        >
                                            Invoice this PO
                                        </Link>
                                    </Button>
                                </TableCell>
                            </TableRow>
                        ))}
                        {orders.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No sent or received purchase orders to
                                    invoice.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
        </AppLayout>
    );
}

function Field({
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
        <div className="grid gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            {children}
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}
