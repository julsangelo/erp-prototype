import { Link, useForm, usePage } from '@inertiajs/react';
import type { ReactNode, SubmitEvent } from 'react';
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
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/app-layout';
import { index, show, store, update } from '@/routes/purchasing/suppliers';
import FieldError from '../field-error';
import { fieldStyle, invalidLabel } from '../format';

type Option = { value: string; label: string };

type EwtCode = { code: string; label: string; rate: string };

type SupplierValues = {
    id: number;
    code: string;
    name: string;
    trade_name: string | null;
    tin: string | null;
    vat_status: string;
    address: string | null;
    city: string | null;
    contact_person: string | null;
    email: string | null;
    phone: string | null;
    default_ewt_atc: string | null;
    default_ewt_rate: string | null;
    service_ewt_atc: string | null;
    service_ewt_rate: string | null;
    payment_terms_days: number;
    currency: string;
    match_mode: string;
    qty_tolerance_pct: string | null;
    price_tolerance_pct: string | null;
    price_tolerance_amount: string | null;
    default_line_type: string;
    is_preferred: boolean;
    is_subcontractor?: boolean;
    notes: string | null;
};

type Defaults = {
    match_mode: string;
    qty_tolerance_pct: string;
    price_tolerance_pct: string;
    price_tolerance_amount: string;
};

type Options = {
    vatStatuses: Option[];
    matchModes: Option[];
    lineTypes: Option[];
    ewtCodes: EwtCode[];
};

type FormData = {
    code: string;
    name: string;
    trade_name: string;
    tin: string;
    vat_status: string;
    address: string;
    city: string;
    contact_person: string;
    email: string;
    phone: string;
    default_ewt_atc: string;
    default_ewt_rate: string;
    service_ewt_atc: string;
    service_ewt_rate: string;
    payment_terms_days: string;
    currency: string;
    match_mode: string;
    qty_tolerance_pct: string;
    price_tolerance_pct: string;
    price_tolerance_amount: string;
    default_line_type: string;
    is_preferred: boolean;
    is_subcontractor: boolean;
    notes: string;
};

const NONE = 'none';

export default function SupplierForm({
    supplier,
    defaults,
    options,
}: {
    supplier: SupplierValues | null;
    defaults: Defaults;
    options: Options;
}) {
    const { purchasing } = usePage().props;
    const multiCurrency = Boolean(purchasing?.features.multi_currency);
    const stockLines = Boolean(purchasing?.features.stock_lines);
    const subcontracting = Boolean(purchasing?.features.subcontracting);
    const form = useForm<FormData>({
        code: supplier?.code ?? '',
        name: supplier?.name ?? '',
        trade_name: supplier?.trade_name ?? '',
        tin: supplier?.tin ?? '',
        vat_status: supplier?.vat_status ?? 'vat',
        address: supplier?.address ?? '',
        city: supplier?.city ?? '',
        contact_person: supplier?.contact_person ?? '',
        email: supplier?.email ?? '',
        phone: supplier?.phone ?? '',
        default_ewt_atc: supplier?.default_ewt_atc ?? NONE,
        default_ewt_rate: supplier?.default_ewt_rate ?? '',
        service_ewt_atc: supplier?.service_ewt_atc ?? NONE,
        service_ewt_rate: supplier?.service_ewt_rate ?? '',
        payment_terms_days: String(supplier?.payment_terms_days ?? 30),
        currency: supplier?.currency ?? 'PHP',
        match_mode: supplier?.match_mode ?? defaults.match_mode,
        qty_tolerance_pct: supplier?.qty_tolerance_pct ?? '',
        price_tolerance_pct: supplier?.price_tolerance_pct ?? '',
        price_tolerance_amount: supplier?.price_tolerance_amount ?? '',
        default_line_type:
            supplier?.default_line_type ?? (stockLines ? 'stock' : 'non_stock'),
        is_preferred: supplier?.is_preferred ?? false,
        is_subcontractor: supplier?.is_subcontractor ?? false,
        notes: supplier?.notes ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const title = supplier ? 'Edit ' + supplier.name : 'New supplier';

    function set(field: keyof FormData, value: string | boolean) {
        form.setData((data) => ({ ...data, [field]: value }));
        form.clearErrors(field);
    }

    function pickEwt(field: 'default_ewt' | 'service_ewt', code: string): void {
        const rate = options.ewtCodes.find((ewt) => ewt.code === code)?.rate;

        form.setData((data) => ({
            ...data,
            [field + '_atc']: code,
            [field + '_rate']: code === NONE ? '' : (rate ?? ''),
        }));
        form.clearErrors(`${field}_atc`, `${field}_rate`);
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((data) => {
            const blankToNull = (value: string) =>
                value.trim() === '' ? null : value.trim();

            return {
                ...data,
                trade_name: blankToNull(data.trade_name),
                tin: blankToNull(data.tin),
                address: blankToNull(data.address),
                city: blankToNull(data.city),
                contact_person: blankToNull(data.contact_person),
                email: blankToNull(data.email),
                phone: blankToNull(data.phone),
                default_ewt_atc:
                    data.default_ewt_atc === NONE ? null : data.default_ewt_atc,
                default_ewt_rate: blankToNull(data.default_ewt_rate),
                service_ewt_atc:
                    data.service_ewt_atc === NONE ? null : data.service_ewt_atc,
                service_ewt_rate: blankToNull(data.service_ewt_rate),
                payment_terms_days: Number(data.payment_terms_days),
                currency: multiCurrency ? data.currency : 'PHP',
                qty_tolerance_pct: blankToNull(data.qty_tolerance_pct),
                price_tolerance_pct: blankToNull(data.price_tolerance_pct),
                price_tolerance_amount: blankToNull(
                    data.price_tolerance_amount,
                ),
                notes: blankToNull(data.notes),
            };
        });
        form.submit(supplier ? update(supplier.id) : store(), {
            preserveScroll: true,
        });
    }

    function text(
        field: keyof FormData,
        label: string,
        props: {
            placeholder?: string;
            maxLength?: number;
            type?: string;
            inputMode?: 'decimal' | 'numeric';
            help?: string;
        } = {},
    ) {
        const value = form.data[field];

        return (
            <Field
                id={field}
                label={label}
                error={errors[field]}
                help={props.help}
            >
                <Input
                    id={field}
                    name={field}
                    type={props.type ?? 'text'}
                    inputMode={props.inputMode}
                    value={typeof value === 'string' ? value : ''}
                    placeholder={props.placeholder}
                    maxLength={props.maxLength}
                    className={fieldStyle}
                    onChange={(event) => set(field, event.target.value)}
                    aria-invalid={Boolean(errors[field])}
                    aria-describedby={
                        errors[field] ? field + '-error' : undefined
                    }
                />
            </Field>
        );
    }

    function choice(
        field: keyof FormData,
        label: string,
        choices: Option[],
        onChange?: (value: string) => void,
    ) {
        const value = form.data[field];

        return (
            <Field id={field} label={label} error={errors[field]}>
                <Select
                    value={typeof value === 'string' ? value : ''}
                    onValueChange={(next) =>
                        onChange ? onChange(next) : set(field, next)
                    }
                >
                    <SelectTrigger
                        id={field}
                        className={
                            'w-full data-[size=default]:h-10 ' + fieldStyle
                        }
                        aria-invalid={Boolean(errors[field])}
                    >
                        <SelectValue />
                    </SelectTrigger>
                    <SelectContent position="popper">
                        {choices.map((option) => (
                            <SelectItem key={option.value} value={option.value}>
                                {option.label}
                            </SelectItem>
                        ))}
                    </SelectContent>
                </Select>
            </Field>
        );
    }

    const ewtChoices: Option[] = [
        { value: NONE, label: 'None' },
        ...options.ewtCodes.map((ewt) => ({
            value: ewt.code,
            label: ewt.code + ' · ' + ewt.label,
        })),
    ];
    const lineTypeChoices = options.lineTypes.filter(
        (type) => stockLines || type.value !== 'stock',
    );

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Suppliers', href: index().url },
                ...(supplier
                    ? [{ label: supplier.name, href: show(supplier.id).url }]
                    : []),
                { label: supplier ? 'Edit' : 'New supplier' },
            ]}
        >
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    {title}
                </h1>
                <p className="text-sm text-muted-foreground">
                    Empty tolerances use the company defaults from Purchasing
                    settings.
                </p>
            </div>

            <form onSubmit={submit} noValidate className="grid max-w-4xl gap-6">
                <Section title="Supplier">
                    {text('code', 'Code', {
                        placeholder: 'DFC',
                        maxLength: 20,
                    })}
                    {text('name', 'Registered name', { maxLength: 255 })}
                    {text('trade_name', 'What they supply / trade name', {
                        maxLength: 255,
                    })}
                    {text('tin', 'TIN', {
                        placeholder: '000-000-000-00000',
                        maxLength: 17,
                    })}
                    {choice('vat_status', 'Registration', options.vatStatuses)}
                    <div className="flex items-center justify-between gap-4 rounded-md border border-border/70 px-3 py-2.5 sm:mt-6">
                        <Label htmlFor="is_preferred" className="font-medium">
                            Preferred supplier
                        </Label>
                        <Switch
                            id="is_preferred"
                            checked={form.data.is_preferred}
                            onCheckedChange={(checked) =>
                                set('is_preferred', checked)
                            }
                        />
                    </div>
                    {subcontracting && (
                        <div className="grid gap-1">
                            <div className="flex items-center justify-between gap-4 rounded-md border border-border/70 px-3 py-2.5">
                                <Label
                                    htmlFor="is_subcontractor"
                                    className="font-medium"
                                >
                                    Subcontractor
                                </Label>
                                <Switch
                                    id="is_subcontractor"
                                    checked={form.data.is_subcontractor}
                                    onCheckedChange={(checked) =>
                                        set('is_subcontractor', checked)
                                    }
                                />
                            </div>
                            <FieldError
                                id="is_subcontractor-error"
                                message={errors.is_subcontractor}
                            />
                        </div>
                    )}
                </Section>

                <Section title="Contact">
                    {text('contact_person', 'Contact person', {
                        maxLength: 255,
                    })}
                    {text('email', 'Email', { type: 'email', maxLength: 254 })}
                    {text('phone', 'Phone', { maxLength: 50 })}
                    {text('city', 'City', { maxLength: 255 })}
                    {text('address', 'Address', { maxLength: 255 })}
                </Section>

                <Section title="Tax and payment">
                    {choice(
                        'default_ewt_atc',
                        'EWT on goods',
                        ewtChoices,
                        (code) => pickEwt('default_ewt', code),
                    )}
                    {text('default_ewt_rate', 'Goods EWT rate (%)', {
                        inputMode: 'decimal',
                    })}
                    {choice(
                        'service_ewt_atc',
                        'EWT on services',
                        ewtChoices,
                        (code) => pickEwt('service_ewt', code),
                    )}
                    {text('service_ewt_rate', 'Services EWT rate (%)', {
                        inputMode: 'decimal',
                    })}
                    {text('payment_terms_days', 'Payment terms (days)', {
                        inputMode: 'numeric',
                    })}
                    {multiCurrency &&
                        text('currency', 'Currency', {
                            placeholder: 'PHP',
                            maxLength: 3,
                        })}
                </Section>

                <Section title="Purchasing rules">
                    {choice('match_mode', 'Matching', options.matchModes)}
                    {choice(
                        'default_line_type',
                        'Default line type',
                        lineTypeChoices,
                    )}
                    {text('qty_tolerance_pct', 'Quantity tolerance (±%)', {
                        inputMode: 'decimal',
                        placeholder: defaults.qty_tolerance_pct + ' (default)',
                    })}
                    {text('price_tolerance_pct', 'Price tolerance (±%)', {
                        inputMode: 'decimal',
                        placeholder:
                            defaults.price_tolerance_pct + ' (default)',
                    })}
                    {text('price_tolerance_amount', 'Price tolerance (₱)', {
                        inputMode: 'decimal',
                        placeholder:
                            defaults.price_tolerance_amount + ' (default)',
                    })}
                </Section>

                <section className="grid gap-2">
                    <Label
                        htmlFor="notes"
                        data-invalid={Boolean(errors.notes) || undefined}
                        className={invalidLabel}
                    >
                        Notes
                    </Label>
                    <textarea
                        id="notes"
                        name="notes"
                        rows={3}
                        maxLength={2000}
                        value={form.data.notes}
                        onChange={(event) => set('notes', event.target.value)}
                        className="w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-none outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 dark:bg-muted/50"
                        aria-invalid={Boolean(errors.notes)}
                    />
                    <FieldError id="notes-error" message={errors.notes} />
                </section>

                <div className="flex justify-end gap-2 border-t pt-4">
                    <Button asChild variant="outline" size="sm">
                        <Link href={supplier ? show(supplier.id) : index()}>
                            Cancel
                        </Link>
                    </Button>
                    <Button type="submit" size="sm" disabled={form.processing}>
                        {form.processing
                            ? 'Saving…'
                            : supplier
                              ? 'Save changes'
                              : 'Create supplier'}
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}

function Section({ title, children }: { title: string; children: ReactNode }) {
    return (
        <fieldset className="grid gap-4 rounded-lg border border-border p-4">
            <legend className="px-1 text-[15px] font-semibold">{title}</legend>
            <div className="grid gap-4 sm:grid-cols-2">{children}</div>
        </fieldset>
    );
}

function Field({
    id,
    label,
    error,
    help,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    help?: string;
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
            {help && <p className="text-xs text-muted-foreground">{help}</p>}
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}
