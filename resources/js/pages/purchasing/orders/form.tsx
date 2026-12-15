import { Link, router, useForm, usePage } from '@inertiajs/react';
import type { ReactNode, SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import AccountPicker from '@/components/accounting/account-picker';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { formatDecimal, roundTo } from '@/lib/decimal';
import type { Decimal } from '@/lib/decimal';
import { previewAmount, previewTotals } from '@/lib/purchase-orders';
import { cn } from '@/lib/utils';
import {
    amend,
    create,
    index,
    show,
    store,
    update,
} from '@/routes/purchasing/orders';
import { show as showRequest } from '@/routes/purchasing/requests';
import type {
    LineTypeKey,
    PurchaseOrderFormProps,
} from '@/types/purchase-orders';

const NONE = 'none';

type LineForm = {
    key: string;
    id: number | null;
    request_line_id: number | null;
    agreement_line_id: number | null;
    price_source: 'agreement' | 'price_list' | 'estimate' | null;
    line_type: LineTypeKey;
    item_id: string;
    description: string;
    expense_account: string;
    asset_class: string;
    bom_id: string;
    deliver_to_location_id: string;
    qty: string;
    uom_id: string;
    uom_label: string;
    unit_price: string;
    vat_type: string;
    ewt_atc: string;
    qty_received: string | null;
};

type OrderForm = {
    supplier_id: string;
    order_date: string;
    expected_date: string;
    department_id: string;
    ship_to_location_id: string;
    currency: string;
    fx_rate: string;
    payment_terms_days: string;
    notes: string;
    is_dropship: boolean;
    dropship_customer_name: string;
    dropship_contact: string;
    dropship_phone: string;
    dropship_address: string;
    dropship_customer_ref: string;
    change_note: string;
    lines: LineForm[];
};

/** Two decimals with thousands separators, rounded HALF_UP like the server. */
const pesos = (value: Decimal) => formatDecimal(roundTo(value, 2));

let nextKey = 0;
const newKey = () => 'line-' + nextKey++;

function toId(value: number | null | undefined): string {
    return value === null || value === undefined ? '' : String(value);
}

export default function PurchaseOrderFormPage({
    mode,
    order,
    defaults,
    options,
    settings,
    prefill,
}: PurchaseOrderFormProps) {
    const { purchasing } = usePage().props;
    const multiCurrency = purchasing?.features.multi_currency ?? false;
    const stockLines = purchasing?.features.stock_lines ?? false;
    const dropship = purchasing?.features.dropship ?? false;
    const amending = mode === 'amend';
    const supplierById = new Map(
        options.suppliers.map((supplier) => [String(supplier.id), supplier]),
    );
    const itemById = new Map(
        options.items.map((item) => [String(item.id), item]),
    );
    const ewtRate = new Map(
        options.ewtCodes.map((code) => [code.code, code.rate]),
    );

    function ewtFor(supplierId: string, type: LineTypeKey): string {
        const supplier = supplierById.get(supplierId);

        return (
            (type === 'service' || type === 'subcontract'
                ? supplier?.service_ewt_atc
                : supplier?.default_ewt_atc) ?? ''
        );
    }

    function blankLine(supplierId: string): LineForm {
        const supplier = supplierById.get(supplierId);
        const type: LineTypeKey = supplier?.default_line_type ?? 'non_stock';

        return {
            key: newKey(),
            id: null,
            request_line_id: null,
            agreement_line_id: null,
            price_source: null,
            line_type: type,
            item_id: '',
            description: '',
            expense_account: '',
            asset_class: '',
            bom_id: '',
            deliver_to_location_id: '',
            qty: '',
            uom_id: '',
            uom_label: '',
            unit_price: '',
            vat_type: supplier?.vat_status === 'non_vat' ? 'exempt' : 'vatable',
            ewt_atc: ewtFor(supplierId, type),
            qty_received: null,
        };
    }

    const form = useForm<OrderForm>({
        supplier_id: toId(order?.supplier_id ?? prefill?.supplier_id),
        order_date: order?.order_date ?? defaults.order_date,
        expected_date: order?.expected_date ?? '',
        department_id: toId(
            order?.department_id ?? prefill?.request.department_id,
        ),
        ship_to_location_id: toId(order?.ship_to_location_id),
        currency: order?.currency ?? 'PHP',
        fx_rate: order?.fx_rate ?? '1',
        payment_terms_days: order
            ? String(order.payment_terms_days)
            : toId(
                  supplierById.get(toId(prefill?.supplier_id))
                      ?.payment_terms_days,
              ),
        notes: order?.notes ?? '',
        is_dropship: order?.is_dropship ?? false,
        dropship_customer_name: order?.dropship_customer_name ?? '',
        dropship_contact: order?.dropship_contact ?? '',
        dropship_phone: order?.dropship_phone ?? '',
        dropship_address: order?.dropship_address ?? '',
        dropship_customer_ref: order?.dropship_customer_ref ?? '',
        change_note: '',
        lines: order?.lines.length
            ? order.lines.map((line) => ({
                  key: newKey(),
                  id: line.id,
                  request_line_id: line.request_line_id ?? null,
                  agreement_line_id: line.agreement_line_id ?? null,
                  price_source: null,
                  line_type: line.line_type,
                  item_id: toId(line.item_id),
                  description: line.description ?? '',
                  expense_account: line.expense_account ?? '',
                  asset_class: line.asset_class ?? '',
                  bom_id: toId(line.bom_id ?? null),
                  deliver_to_location_id: toId(line.deliver_to_location_id),
                  qty: line.qty ?? '',
                  uom_id: toId(line.uom_id),
                  uom_label: line.uom_label ?? '',
                  unit_price: line.unit_price ?? '',
                  vat_type: line.vat_type,
                  ewt_atc: line.ewt_atc ?? '',
                  qty_received: line.qty_received,
              }))
            : prefill
              ? prefill.lines.map((line) => ({
                    ...blankLine(toId(prefill.supplier_id)),
                    request_line_id: line.request_line_id,
                    agreement_line_id: line.agreement_line_id ?? null,
                    price_source: line.price_source,
                    line_type: line.line_type,
                    item_id: String(line.item_id),
                    description: line.description,
                    qty: line.qty ?? '',
                    uom_id: String(line.uom_id),
                    unit_price: line.unit_price ?? '',
                    ewt_atc: ewtFor(toId(prefill.supplier_id), line.line_type),
                }))
              : [blankLine(toId(order?.supplier_id))],
    });
    const data = form.data;
    const errors = form.errors as Record<string, string | undefined>;
    const pageErrors = usePage().props.errors as Record<string, string>;
    const lineTypeOptions =
        dropship && data.is_dropship
            ? options.lineTypes.filter((option) => option.value === 'stock')
            : options.lineTypes;

    /** Subcontract is offered only for a subcontractor supplier (or a line that already is one). */
    function lineTypeChoices(line: LineForm) {
        const subcontractor =
            supplierById.get(data.supplier_id)?.is_subcontractor === true;

        return lineTypeOptions.filter(
            (option) =>
                option.value !== 'subcontract' ||
                subcontractor ||
                line.line_type === 'subcontract',
        );
    }
    const locationOptions = [
        { value: NONE, label: '—' },
        ...options.locations.map((location) => ({
            value: String(location.id),
            label: location.label,
        })),
    ];
    const ewtOptions = [
        { value: NONE, label: 'None' },
        ...options.ewtCodes.map((code) => ({
            value: code.code,
            label: code.code + ' · ' + code.label,
        })),
    ];

    function set<K extends keyof OrderForm>(key: K, value: OrderForm[K]) {
        form.setData((previous) => ({ ...previous, [key]: value }));
        form.clearErrors(key);
    }

    function setLine(position: number, patch: Partial<LineForm>) {
        form.setData((previous) => ({
            ...previous,
            lines: previous.lines.map((line, at) =>
                at === position ? { ...line, ...patch } : line,
            ),
        }));
    }

    function pickSupplier(value: string) {
        const supplier = supplierById.get(value);

        form.setData((previous) => ({
            ...previous,
            supplier_id: value,
            payment_terms_days: supplier
                ? String(supplier.payment_terms_days)
                : previous.payment_terms_days,
            currency:
                supplier && multiCurrency
                    ? supplier.currency
                    : previous.currency,
            lines: previous.lines.map((line) =>
                line.id === null &&
                line.item_id === '' &&
                line.description === '' &&
                line.qty === ''
                    ? { ...blankLine(value), key: line.key }
                    : line,
            ),
        }));
        form.clearErrors('supplier_id');

        if (prefill && supplier) {
            // The price list depends on the supplier: ask the server for the matching prices.
            router.get(
                create({
                    query: {
                        request: prefill.request.id,
                        lines: prefill.lines
                            .map((line) => line.request_line_id)
                            .join(','),
                        supplier_id: supplier.id,
                    },
                }),
                {},
                {
                    only: ['prefill'],
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                    onSuccess: (page) => {
                        const fresh = (
                            page.props as unknown as PurchaseOrderFormProps
                        ).prefill;

                        if (!fresh) {
                            return;
                        }

                        form.setData((previous) => ({
                            ...previous,
                            lines: previous.lines.map((line) => {
                                const match = fresh.lines.find(
                                    (row) =>
                                        row.request_line_id ===
                                        line.request_line_id,
                                );

                                return match
                                    ? {
                                          ...line,
                                          unit_price: match.unit_price ?? '',
                                          price_source: match.price_source,
                                          agreement_line_id:
                                              match.agreement_line_id ?? null,
                                      }
                                    : line;
                            }),
                        }));
                    },
                },
            );
        }
    }

    function pickType(position: number, type: LineTypeKey) {
        const supplier = supplierById.get(data.supplier_id);
        const line = data.lines[position];
        const item = itemById.get(line.item_id);

        setLine(position, {
            line_type: type,
            item_id:
                (type === 'stock' || type === 'subcontract') &&
                item &&
                !item.stockable
                    ? ''
                    : line.item_id,
            bom_id: type === 'subcontract' ? line.bom_id : '',
            ewt_atc:
                line.id === null
                    ? ((type === 'service' || type === 'subcontract'
                          ? supplier?.service_ewt_atc
                          : supplier?.default_ewt_atc) ?? '')
                    : line.ewt_atc,
        });
    }

    /** Active agreement lines of the chosen supplier for a stock line's item and unit. */
    function agreementsFor(line: LineForm) {
        return line.line_type === 'stock' && line.item_id && line.uom_id
            ? options.agreements.filter(
                  (option) =>
                      String(option.supplier_id) === data.supplier_id &&
                      String(option.item_id) === line.item_id &&
                      String(option.uom_id) === line.uom_id,
              )
            : [];
    }

    function pickAgreement(position: number, value: string) {
        const option = options.agreements.find(
            (entry) => String(entry.id) === value,
        );

        setLine(
            position,
            option
                ? {
                      agreement_line_id: option.id,
                      unit_price:
                          option.unit_price ?? data.lines[position].unit_price,
                      price_source: 'agreement',
                  }
                : { agreement_line_id: null, price_source: null },
        );
    }

    function pickItem(position: number, value: string) {
        const item = itemById.get(value);

        setLine(position, {
            item_id: value === NONE ? '' : value,
            uom_id: item ? String(item.default_uom_id) : '',
            bom_id: '',
            description:
                item && data.lines[position].description === ''
                    ? item.name
                    : data.lines[position].description,
        });
    }

    const preview = previewTotals(
        data.lines.map((line) => ({
            qty: line.qty,
            unit_price: line.unit_price,
            vat_type: line.vat_type,
            ewt_rate: line.ewt_atc ? (ewtRate.get(line.ewt_atc) ?? '') : '',
        })),
        settings,
    );

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((values) => ({
            supplier_id: values.supplier_id ? Number(values.supplier_id) : null,
            order_date: values.order_date,
            expected_date: values.expected_date || null,
            department_id: values.department_id
                ? Number(values.department_id)
                : null,
            ship_to_location_id: values.ship_to_location_id
                ? Number(values.ship_to_location_id)
                : null,
            currency: multiCurrency ? values.currency : null,
            fx_rate:
                multiCurrency && values.currency !== 'PHP'
                    ? values.fx_rate || null
                    : null,
            payment_terms_days: values.payment_terms_days
                ? Number(values.payment_terms_days)
                : null,
            notes: values.notes || null,
            // Switched off in settings: the drop-ship fields are neither shown nor sent.
            ...(dropship
                ? {
                      is_dropship: values.is_dropship,
                      dropship_customer_name: values.is_dropship
                          ? values.dropship_customer_name || null
                          : null,
                      dropship_contact: values.is_dropship
                          ? values.dropship_contact || null
                          : null,
                      dropship_phone: values.is_dropship
                          ? values.dropship_phone || null
                          : null,
                      dropship_address: values.is_dropship
                          ? values.dropship_address || null
                          : null,
                      dropship_customer_ref: values.is_dropship
                          ? values.dropship_customer_ref || null
                          : null,
                  }
                : {}),
            change_note: amending ? values.change_note || null : null,
            lines: values.lines.map((line) => ({
                id: line.id,
                request_line_id: line.request_line_id,
                agreement_line_id:
                    line.id !== null && amending
                        ? line.agreement_line_id
                        : agreementsFor(line).some(
                                (option) =>
                                    option.id === line.agreement_line_id,
                            )
                          ? line.agreement_line_id
                          : null,
                line_type: line.line_type,
                item_id: line.item_id ? Number(line.item_id) : null,
                description: line.description || null,
                expense_account:
                    line.line_type === 'stock'
                        ? null
                        : line.expense_account || null,
                asset_class:
                    line.line_type === 'asset'
                        ? line.asset_class || null
                        : null,
                bom_id:
                    line.line_type === 'subcontract' && line.bom_id
                        ? Number(line.bom_id)
                        : null,
                deliver_to_location_id: line.deliver_to_location_id
                    ? Number(line.deliver_to_location_id)
                    : null,
                qty: line.qty,
                uom_id:
                    line.item_id && line.uom_id ? Number(line.uom_id) : null,
                uom_label: line.item_id ? null : line.uom_label || null,
                unit_price: line.unit_price,
                vat_type: line.vat_type,
                ewt_atc: line.ewt_atc || null,
            })),
        }));

        const target =
            order === null
                ? store()
                : amending
                  ? amend(order.id)
                  : update(order.id);

        form.submit(target, { preserveScroll: true });
    }

    const title =
        order === null
            ? 'New purchase order'
            : amending
              ? 'Amend ' + order.number + ' (Rev ' + order.next_revision + ')'
              : 'Edit ' + order.number;

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase orders', href: index().url },
                ...(order
                    ? [{ label: order.number, href: show(order.id).url }]
                    : []),
                { label: order === null ? 'New' : amending ? 'Amend' : 'Edit' },
            ]}
        >
            <PageHeader
                title={title}
                subtitle={
                    amending
                        ? 'The change goes through approval again with the new total. The order stays as it is until the amendment is approved.'
                        : 'Draft purchase order. Submit it for approval from the order page once the lines are complete.'
                }
            />

            {prefill && (
                <p className="rounded-md border border-border bg-muted/40 px-3 py-2 text-sm">
                    Lines from{' '}
                    <Link
                        href={showRequest(prefill.request.id)}
                        className="font-medium hover:underline"
                    >
                        {prefill.request.number}
                    </Link>
                    . Choose the supplier to fill in prices from its price list;
                    lines without a list price use the estimated cost.
                </p>
            )}

            {(pageErrors.document || pageErrors.lines) && (
                <p
                    role="alert"
                    className="rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-500/30 dark:bg-red-500/10 dark:text-red-300"
                >
                    {pageErrors.document ?? pageErrors.lines}
                </p>
            )}

            <form onSubmit={save} className="grid gap-6" noValidate>
                <section
                    aria-labelledby="po-header"
                    className="grid gap-4 rounded-lg border border-border p-4"
                >
                    <h2 id="po-header" className="text-[15px] font-semibold">
                        Order
                    </h2>
                    <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <Field
                            id="supplier_id"
                            label="Supplier"
                            error={errors.supplier_id}
                            className="lg:col-span-2"
                        >
                            {amending ? (
                                <p className="flex h-10 items-center text-sm">
                                    {order?.supplier_name}
                                </p>
                            ) : (
                                <SelectBox
                                    id="supplier_id"
                                    className="h-10"
                                    value={data.supplier_id}
                                    placeholder="Choose a supplier"
                                    invalid={Boolean(errors.supplier_id)}
                                    options={options.suppliers.map(
                                        (supplier) => ({
                                            value: String(supplier.id),
                                            label:
                                                supplier.name +
                                                ' · ' +
                                                supplier.code,
                                        }),
                                    )}
                                    onChange={pickSupplier}
                                />
                            )}
                        </Field>
                        <Field
                            id="order_date"
                            label="Order date"
                            error={errors.order_date}
                        >
                            <Input
                                id="order_date"
                                type="date"
                                value={data.order_date}
                                onChange={(event) =>
                                    set('order_date', event.target.value)
                                }
                                aria-invalid={Boolean(errors.order_date)}
                                className={fieldStyle}
                            />
                        </Field>
                        <Field
                            id="expected_date"
                            label="Expected delivery"
                            error={errors.expected_date}
                        >
                            <Input
                                id="expected_date"
                                type="date"
                                value={data.expected_date}
                                onChange={(event) =>
                                    set('expected_date', event.target.value)
                                }
                                aria-invalid={Boolean(errors.expected_date)}
                                className={fieldStyle}
                            />
                        </Field>
                        {!(dropship && data.is_dropship) && (
                            <Field
                                id="ship_to_location_id"
                                label="Ship to"
                                error={errors.ship_to_location_id}
                            >
                                <SelectBox
                                    id="ship_to_location_id"
                                    className="h-10"
                                    value={data.ship_to_location_id || NONE}
                                    options={locationOptions}
                                    onChange={(value) =>
                                        set(
                                            'ship_to_location_id',
                                            value === NONE ? '' : value,
                                        )
                                    }
                                />
                            </Field>
                        )}
                        <Field
                            id="department_id"
                            label="Department"
                            error={errors.department_id}
                        >
                            <SelectBox
                                id="department_id"
                                className="h-10"
                                value={data.department_id || NONE}
                                options={[
                                    { value: NONE, label: 'Any department' },
                                    ...options.departments.map(
                                        (department) => ({
                                            value: String(department.id),
                                            label: department.name,
                                        }),
                                    ),
                                ]}
                                onChange={(value) =>
                                    set(
                                        'department_id',
                                        value === NONE ? '' : value,
                                    )
                                }
                            />
                        </Field>
                        <Field
                            id="payment_terms_days"
                            label="Payment terms (days)"
                            error={errors.payment_terms_days}
                        >
                            <Input
                                id="payment_terms_days"
                                inputMode="numeric"
                                value={data.payment_terms_days}
                                onChange={(event) =>
                                    set(
                                        'payment_terms_days',
                                        event.target.value,
                                    )
                                }
                                aria-invalid={Boolean(
                                    errors.payment_terms_days,
                                )}
                                className={fieldStyle}
                            />
                        </Field>
                        {multiCurrency && (
                            <>
                                <Field
                                    id="currency"
                                    label="Currency"
                                    error={errors.currency}
                                >
                                    <SelectBox
                                        id="currency"
                                        className="h-10"
                                        value={data.currency}
                                        options={options.currencies.map(
                                            (code) => ({
                                                value: code,
                                                label: code,
                                            }),
                                        )}
                                        onChange={(value) =>
                                            set('currency', value)
                                        }
                                    />
                                </Field>
                                {data.currency !== 'PHP' && (
                                    <Field
                                        id="fx_rate"
                                        label={
                                            'Rate (₱ per ' + data.currency + ')'
                                        }
                                        error={errors.fx_rate}
                                    >
                                        <Input
                                            id="fx_rate"
                                            inputMode="decimal"
                                            value={data.fx_rate}
                                            onChange={(event) =>
                                                set(
                                                    'fx_rate',
                                                    event.target.value,
                                                )
                                            }
                                            aria-invalid={Boolean(
                                                errors.fx_rate,
                                            )}
                                            className={fieldStyle}
                                        />
                                    </Field>
                                )}
                            </>
                        )}
                    </div>
                    {dropship && (
                        <div className="grid gap-3">
                            <label className="flex items-center gap-2 text-sm font-medium">
                                <input
                                    type="checkbox"
                                    id="is_dropship"
                                    checked={data.is_dropship}
                                    onChange={(event) =>
                                        set('is_dropship', event.target.checked)
                                    }
                                    className="size-4 accent-primary"
                                />
                                Drop-ship: the supplier delivers straight to the
                                customer
                            </label>
                            {errors.is_dropship && (
                                <p
                                    role="alert"
                                    className="text-xs text-destructive"
                                >
                                    {errors.is_dropship}
                                </p>
                            )}
                            {data.is_dropship && (
                                <fieldset className="grid gap-3 rounded-md border border-border p-3 sm:grid-cols-2">
                                    <legend className="px-1 text-[13px] font-semibold">
                                        Deliver to customer
                                    </legend>
                                    <Field
                                        id="dropship_customer_name"
                                        label="Customer name"
                                        error={errors.dropship_customer_name}
                                    >
                                        <Input
                                            id="dropship_customer_name"
                                            value={data.dropship_customer_name}
                                            maxLength={150}
                                            onChange={(event) =>
                                                set(
                                                    'dropship_customer_name',
                                                    event.target.value,
                                                )
                                            }
                                            aria-invalid={Boolean(
                                                errors.dropship_customer_name,
                                            )}
                                            className={fieldStyle}
                                        />
                                    </Field>
                                    <Field
                                        id="dropship_contact"
                                        label="Contact person"
                                        error={errors.dropship_contact}
                                    >
                                        <Input
                                            id="dropship_contact"
                                            value={data.dropship_contact}
                                            maxLength={150}
                                            onChange={(event) =>
                                                set(
                                                    'dropship_contact',
                                                    event.target.value,
                                                )
                                            }
                                            className={fieldStyle}
                                        />
                                    </Field>
                                    <Field
                                        id="dropship_phone"
                                        label="Phone"
                                        error={errors.dropship_phone}
                                    >
                                        <Input
                                            id="dropship_phone"
                                            value={data.dropship_phone}
                                            maxLength={50}
                                            onChange={(event) =>
                                                set(
                                                    'dropship_phone',
                                                    event.target.value,
                                                )
                                            }
                                            className={fieldStyle}
                                        />
                                    </Field>
                                    <Field
                                        id="dropship_customer_ref"
                                        label="Customer's PO number"
                                        error={errors.dropship_customer_ref}
                                    >
                                        <Input
                                            id="dropship_customer_ref"
                                            value={data.dropship_customer_ref}
                                            maxLength={100}
                                            onChange={(event) =>
                                                set(
                                                    'dropship_customer_ref',
                                                    event.target.value,
                                                )
                                            }
                                            className={fieldStyle}
                                        />
                                    </Field>
                                    <Field
                                        id="dropship_address"
                                        label="Delivery address"
                                        error={errors.dropship_address}
                                        className="sm:col-span-2"
                                    >
                                        <textarea
                                            id="dropship_address"
                                            value={data.dropship_address}
                                            onChange={(event) =>
                                                set(
                                                    'dropship_address',
                                                    event.target.value,
                                                )
                                            }
                                            rows={2}
                                            maxLength={1000}
                                            aria-invalid={Boolean(
                                                errors.dropship_address,
                                            )}
                                            className="rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-muted/50"
                                        />
                                    </Field>
                                </fieldset>
                            )}
                        </div>
                    )}
                    <Field
                        id="notes"
                        label="Notes to supplier"
                        error={errors.notes}
                    >
                        <textarea
                            id="notes"
                            value={data.notes}
                            onChange={(event) =>
                                set('notes', event.target.value)
                            }
                            rows={2}
                            maxLength={2000}
                            className="rounded-md border border-input bg-transparent px-3 py-2 text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-muted/50"
                        />
                    </Field>
                </section>

                <section aria-labelledby="po-lines" className="grid gap-3">
                    <div className="flex items-center justify-between gap-2">
                        <h2 id="po-lines" className="text-[15px] font-semibold">
                            Lines
                        </h2>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() =>
                                form.setData('lines', [
                                    ...data.lines,
                                    blankLine(data.supplier_id),
                                ])
                            }
                        >
                            Add line
                        </Button>
                    </div>
                    {errors.lines && (
                        <FieldError id="lines-error" message={errors.lines} />
                    )}

                    {data.lines.map((line, position) => {
                        const item = itemById.get(line.item_id);
                        const received = Number(line.qty_received ?? 0) > 0;
                        const err = (field: string) =>
                            errors['lines.' + position + '.' + field];
                        const id = (field: string) =>
                            'line-' + position + '-' + field;
                        const itemOptions = options.items
                            .filter(
                                (option) =>
                                    (line.line_type !== 'stock' &&
                                        line.line_type !== 'subcontract') ||
                                    option.stockable,
                            )
                            .map((option) => ({
                                value: String(option.id),
                                label: option.sku + ' ' + option.name,
                            }));
                        const showItem =
                            line.line_type === 'stock' ||
                            line.line_type === 'subcontract' ||
                            (stockLines && options.items.length > 0) ||
                            line.item_id !== '';

                        return (
                            <fieldset
                                key={line.key}
                                className="grid gap-3 rounded-lg border border-border p-4"
                            >
                                <legend className="sr-only">
                                    Line {position + 1}
                                </legend>
                                <div className="flex flex-wrap items-start justify-between gap-2">
                                    <span className="text-sm font-medium">
                                        Line {position + 1}
                                        {received && (
                                            <span className="ml-2 text-xs font-normal text-muted-foreground">
                                                {line.qty_received} received —
                                                type and item are locked
                                            </span>
                                        )}
                                    </span>
                                    <div className="flex items-center gap-3">
                                        <span className="text-sm tabular-nums">
                                            {pesos(previewAmount(line))}
                                        </span>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            disabled={
                                                received ||
                                                data.lines.length === 1
                                            }
                                            onClick={() =>
                                                form.setData(
                                                    'lines',
                                                    data.lines.filter(
                                                        (_, at) =>
                                                            at !== position,
                                                    ),
                                                )
                                            }
                                        >
                                            Remove
                                        </Button>
                                    </div>
                                </div>
                                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-6">
                                    <Field
                                        id={id('line_type')}
                                        label="Type"
                                        error={err('line_type')}
                                    >
                                        <SelectBox
                                            id={id('line_type')}
                                            className="h-10"
                                            value={line.line_type}
                                            disabled={received}
                                            invalid={Boolean(err('line_type'))}
                                            options={
                                                lineTypeChoices(line).some(
                                                    (option) =>
                                                        option.value ===
                                                        line.line_type,
                                                )
                                                    ? lineTypeChoices(line)
                                                    : [
                                                          {
                                                              value: line.line_type,
                                                              label:
                                                                  options.lineTypes.find(
                                                                      (
                                                                          option,
                                                                      ) =>
                                                                          option.value ===
                                                                          line.line_type,
                                                                  )?.label ??
                                                                  (line.line_type ===
                                                                  'subcontract'
                                                                      ? 'Subcontract (switched off)'
                                                                      : 'Stock (switched off)'),
                                                          },
                                                          ...lineTypeChoices(
                                                              line,
                                                          ),
                                                      ]
                                            }
                                            onChange={(value) =>
                                                pickType(
                                                    position,
                                                    value as LineTypeKey,
                                                )
                                            }
                                        />
                                    </Field>
                                    {showItem && (
                                        <Field
                                            id={id('item_id')}
                                            label={
                                                line.line_type === 'stock' ||
                                                line.line_type === 'subcontract'
                                                    ? 'Item'
                                                    : 'Item (optional)'
                                            }
                                            error={err('item_id')}
                                            className="lg:col-span-2"
                                        >
                                            <SelectBox
                                                id={id('item_id')}
                                                className="h-10"
                                                value={line.item_id || NONE}
                                                disabled={received}
                                                invalid={Boolean(
                                                    err('item_id'),
                                                )}
                                                options={[
                                                    {
                                                        value: NONE,
                                                        label:
                                                            line.line_type ===
                                                                'stock' ||
                                                            line.line_type ===
                                                                'subcontract'
                                                                ? 'Choose an item'
                                                                : 'No item',
                                                    },
                                                    ...itemOptions,
                                                ]}
                                                onChange={(value) =>
                                                    pickItem(position, value)
                                                }
                                            />
                                        </Field>
                                    )}
                                    <Field
                                        id={id('description')}
                                        label="Description"
                                        error={err('description')}
                                        className={
                                            showItem
                                                ? 'lg:col-span-3'
                                                : 'lg:col-span-5'
                                        }
                                    >
                                        <Input
                                            id={id('description')}
                                            value={line.description}
                                            maxLength={255}
                                            placeholder={item?.name}
                                            onChange={(event) =>
                                                setLine(position, {
                                                    description:
                                                        event.target.value,
                                                })
                                            }
                                            aria-invalid={Boolean(
                                                err('description'),
                                            )}
                                            className={fieldStyle}
                                        />
                                    </Field>
                                    {(line.line_type === 'non_stock' ||
                                        line.line_type === 'service') && (
                                        <Field
                                            id={id('expense_account')}
                                            label="Expense account"
                                            error={err('expense_account')}
                                        >
                                            <AccountPicker
                                                id={id('expense_account')}
                                                value={line.expense_account}
                                                options={
                                                    options.expenseAccounts
                                                }
                                                onChange={(value) =>
                                                    setLine(position, {
                                                        expense_account: value,
                                                    })
                                                }
                                                invalid={Boolean(
                                                    err('expense_account'),
                                                )}
                                                className={fieldStyle}
                                            />
                                        </Field>
                                    )}
                                    {line.line_type === 'subcontract' && (
                                        <Field
                                            id={id('bom_id')}
                                            label="BOM"
                                            error={err('bom_id')}
                                            className="lg:col-span-2"
                                        >
                                            <SelectBox
                                                id={id('bom_id')}
                                                className="h-10"
                                                value={line.bom_id || NONE}
                                                disabled={received}
                                                invalid={Boolean(err('bom_id'))}
                                                options={[
                                                    {
                                                        value: NONE,
                                                        label: 'Active BOM of the item',
                                                    },
                                                    ...(options.boms ?? [])
                                                        .filter(
                                                            (bom) =>
                                                                String(
                                                                    bom.item_id,
                                                                ) ===
                                                                line.item_id,
                                                        )
                                                        .map((bom) => ({
                                                            value: String(
                                                                bom.id,
                                                            ),
                                                            label: bom.active
                                                                ? bom.label
                                                                : bom.label +
                                                                  ' (not active)',
                                                        })),
                                                ]}
                                                onChange={(value) =>
                                                    setLine(position, {
                                                        bom_id:
                                                            value === NONE
                                                                ? ''
                                                                : value,
                                                    })
                                                }
                                            />
                                        </Field>
                                    )}
                                    {line.line_type === 'asset' && (
                                        <Field
                                            id={id('asset_class')}
                                            label="Asset class"
                                            error={err('asset_class')}
                                        >
                                            <Input
                                                id={id('asset_class')}
                                                value={line.asset_class}
                                                maxLength={100}
                                                placeholder="Equipment"
                                                onChange={(event) =>
                                                    setLine(position, {
                                                        asset_class:
                                                            event.target.value,
                                                    })
                                                }
                                                aria-invalid={Boolean(
                                                    err('asset_class'),
                                                )}
                                                className={fieldStyle}
                                            />
                                        </Field>
                                    )}
                                    <Field
                                        id={id('deliver_to_location_id')}
                                        label="Deliver to"
                                        error={err('deliver_to_location_id')}
                                    >
                                        <SelectBox
                                            id={id('deliver_to_location_id')}
                                            className="h-10"
                                            value={
                                                line.deliver_to_location_id ||
                                                NONE
                                            }
                                            options={locationOptions}
                                            onChange={(value) =>
                                                setLine(position, {
                                                    deliver_to_location_id:
                                                        value === NONE
                                                            ? ''
                                                            : value,
                                                })
                                            }
                                        />
                                    </Field>
                                    <Field
                                        id={id('qty')}
                                        label="Qty"
                                        error={err('qty')}
                                    >
                                        <Input
                                            id={id('qty')}
                                            inputMode="decimal"
                                            value={line.qty}
                                            onChange={(event) =>
                                                setLine(position, {
                                                    qty: event.target.value,
                                                })
                                            }
                                            aria-invalid={Boolean(err('qty'))}
                                            className={cn(
                                                fieldStyle,
                                                'text-right tabular-nums',
                                            )}
                                        />
                                    </Field>
                                    <Field
                                        id={id('unit')}
                                        label="Unit"
                                        error={
                                            err('uom_id') ?? err('uom_label')
                                        }
                                    >
                                        {item ? (
                                            <SelectBox
                                                id={id('unit')}
                                                className="h-10"
                                                value={line.uom_id}
                                                invalid={Boolean(err('uom_id'))}
                                                options={item.uoms.map(
                                                    (uom) => ({
                                                        value: String(uom.id),
                                                        label: uom.symbol,
                                                    }),
                                                )}
                                                onChange={(value) =>
                                                    setLine(position, {
                                                        uom_id: value,
                                                    })
                                                }
                                            />
                                        ) : (
                                            <Input
                                                id={id('unit')}
                                                value={line.uom_label}
                                                maxLength={20}
                                                placeholder="job, rolls, unit"
                                                onChange={(event) =>
                                                    setLine(position, {
                                                        uom_label:
                                                            event.target.value,
                                                    })
                                                }
                                                className={fieldStyle}
                                            />
                                        )}
                                    </Field>
                                    <Field
                                        id={id('unit_price')}
                                        label={
                                            line.line_type === 'subcontract'
                                                ? 'Fee per unit'
                                                : 'Unit price'
                                        }
                                        error={err('unit_price')}
                                    >
                                        <Input
                                            id={id('unit_price')}
                                            inputMode="decimal"
                                            value={line.unit_price}
                                            onChange={(event) =>
                                                setLine(position, {
                                                    unit_price:
                                                        event.target.value,
                                                    price_source: null,
                                                })
                                            }
                                            aria-invalid={Boolean(
                                                err('unit_price'),
                                            )}
                                            className={cn(
                                                fieldStyle,
                                                'text-right tabular-nums',
                                            )}
                                        />
                                        {line.price_source && (
                                            <p className="text-xs text-muted-foreground">
                                                {line.price_source ===
                                                'agreement'
                                                    ? 'Agreement price'
                                                    : line.price_source ===
                                                        'price_list'
                                                      ? 'From the supplier price list'
                                                      : 'Estimated cost from the request'}
                                            </p>
                                        )}
                                        {(line.id === null || !amending) &&
                                            agreementsFor(line).length > 0 && (
                                                <SelectBox
                                                    label="Blanket agreement"
                                                    className="h-10"
                                                    value={
                                                        line.agreement_line_id
                                                            ? String(
                                                                  line.agreement_line_id,
                                                              )
                                                            : NONE
                                                    }
                                                    options={[
                                                        {
                                                            value: NONE,
                                                            label: 'No agreement',
                                                        },
                                                        ...agreementsFor(
                                                            line,
                                                        ).map((option) => ({
                                                            value: String(
                                                                option.id,
                                                            ),
                                                            label:
                                                                option.number +
                                                                (option.remaining
                                                                    ? ' · ' +
                                                                      option.remaining +
                                                                      ' left'
                                                                    : ''),
                                                        })),
                                                    ]}
                                                    onChange={(value) =>
                                                        pickAgreement(
                                                            position,
                                                            value,
                                                        )
                                                    }
                                                />
                                            )}
                                    </Field>
                                    <Field
                                        id={id('vat_type')}
                                        label="VAT"
                                        error={err('vat_type')}
                                    >
                                        <SelectBox
                                            id={id('vat_type')}
                                            className="h-10"
                                            value={line.vat_type}
                                            options={options.vatTypes}
                                            onChange={(value) =>
                                                setLine(position, {
                                                    vat_type: value,
                                                })
                                            }
                                        />
                                    </Field>
                                    {settings.ewt_enabled && (
                                        <Field
                                            id={id('ewt_atc')}
                                            label="EWT"
                                            error={err('ewt_atc')}
                                        >
                                            <SelectBox
                                                id={id('ewt_atc')}
                                                className="h-10"
                                                value={line.ewt_atc || NONE}
                                                options={ewtOptions}
                                                onChange={(value) =>
                                                    setLine(position, {
                                                        ewt_atc:
                                                            value === NONE
                                                                ? ''
                                                                : value,
                                                    })
                                                }
                                            />
                                        </Field>
                                    )}
                                </div>
                            </fieldset>
                        );
                    })}
                </section>

                <div className="grid gap-4 lg:grid-cols-[1fr_22rem]">
                    <div className="grid content-start gap-4">
                        {amending && (
                            <Field
                                id="change_note"
                                label="What changes and why"
                                error={errors.change_note}
                            >
                                <Input
                                    id="change_note"
                                    value={data.change_note}
                                    maxLength={500}
                                    placeholder="e.g. bottles 15,000 → 18,000 for the Q1 run"
                                    onChange={(event) =>
                                        set('change_note', event.target.value)
                                    }
                                    className={fieldStyle}
                                />
                            </Field>
                        )}
                    </div>
                    <section
                        aria-labelledby="po-preview"
                        className="grid content-start gap-2 rounded-lg border border-border p-4"
                    >
                        <h2
                            id="po-preview"
                            className="text-[15px] font-semibold"
                        >
                            Totals (preview)
                        </h2>
                        <dl className="grid gap-1.5 text-sm">
                            <PreviewRow label="Net of VAT">
                                {pesos(preview.base)}
                            </PreviewRow>
                            <PreviewRow label="VAT 12%">
                                {pesos(preview.vat)}
                            </PreviewRow>
                            <PreviewRow label="Total" strong>
                                {pesos(preview.total)}
                            </PreviewRow>
                            {settings.ewt_enabled && (
                                <PreviewRow label="EWT to withhold" minus>
                                    {pesos(preview.ewt)}
                                </PreviewRow>
                            )}
                            <PreviewRow label="Net payable" strong>
                                {pesos(preview.net_payable)}
                            </PreviewRow>
                        </dl>
                        <p className="text-xs text-muted-foreground">
                            {settings.prices_include_vat
                                ? 'Prices include VAT.'
                                : 'Prices exclude VAT.'}{' '}
                            Final amounts are calculated when you save.
                        </p>
                    </section>
                </div>

                <div className="flex flex-wrap justify-end gap-2">
                    <Button asChild variant="outline" size="sm">
                        <Link href={order ? show(order.id).url : index().url}>
                            Cancel
                        </Link>
                    </Button>
                    <Button type="submit" size="sm" disabled={form.processing}>
                        {amending
                            ? 'Submit amendment for approval'
                            : 'Save draft'}
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}

function Field({
    id,
    label,
    error,
    className,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    className?: string;
    children: ReactNode;
}) {
    return (
        <div className={cn('grid min-w-0 content-start gap-1.5', className)}>
            <Label htmlFor={id} data-invalid={error ? true : undefined}>
                {label}
            </Label>
            {children}
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function PreviewRow({
    label,
    strong,
    minus,
    children,
}: {
    label: string;
    strong?: boolean;
    minus?: boolean;
    children: ReactNode;
}) {
    return (
        <div
            className={cn(
                'flex justify-between gap-3',
                strong && 'border-t border-border pt-1.5 font-semibold',
            )}
        >
            <dt className={strong ? '' : 'text-muted-foreground'}>{label}</dt>
            <dd className="whitespace-nowrap tabular-nums">
                {minus ? '−₱' : '₱'}
                {children}
            </dd>
        </div>
    );
}
