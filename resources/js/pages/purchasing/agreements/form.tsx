import { useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { PageHeader, SelectBox } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { index, show, store, update } from '@/routes/purchasing/agreements';
import type { AgreementFormProps } from '@/types/sourcing';
import FieldError from '../field-error';
import { fieldStyle } from '../format';

type LineForm = {
    item_id: string;
    uom_id: string;
    qty_agreed: string;
    unit_price: string;
    min_call_off_qty: string;
    overrun_pct: string;
};

type Values = {
    supplier_id: string;
    valid_from: string;
    valid_to: string;
    currency: string;
    notes: string;
    lines: LineForm[];
};

const blankLine = (): LineForm => ({
    item_id: '',
    uom_id: '',
    qty_agreed: '',
    unit_price: '',
    min_call_off_qty: '',
    overrun_pct: '0',
});

type NumberField =
    | 'qty_agreed'
    | 'unit_price'
    | 'min_call_off_qty'
    | 'overrun_pct';

export default function AgreementForm({
    agreement,
    options,
}: AgreementFormProps) {
    const itemById = new Map(
        options.items.map((item) => [String(item.id), item]),
    );
    const form = useForm<Values>({
        supplier_id: agreement ? String(agreement.supplier_id) : '',
        valid_from: agreement?.valid_from ?? '',
        valid_to: agreement?.valid_to ?? '',
        currency: agreement?.currency ?? 'PHP',
        notes: agreement?.notes ?? '',
        lines: agreement
            ? agreement.lines.map((line) => ({
                  item_id: String(line.item_id),
                  uom_id: String(line.uom_id),
                  qty_agreed: line.qty_agreed,
                  unit_price: line.unit_price,
                  min_call_off_qty: line.min_call_off_qty ?? '',
                  overrun_pct: line.overrun_pct,
              }))
            : [blankLine()],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const title = agreement
        ? 'Edit ' + agreement.number
        : 'New blanket agreement';

    function setLine(position: number, change: Partial<LineForm>) {
        form.setData(
            'lines',
            form.data.lines.map((line, at) =>
                at === position ? { ...line, ...change } : line,
            ),
        );
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            supplier_id: data.supplier_id ? Number(data.supplier_id) : null,
            valid_from: data.valid_from,
            valid_to: data.valid_to,
            currency: options.multi_currency ? data.currency : null,
            notes: data.notes || null,
            lines: data.lines.map((line) => ({
                item_id: line.item_id ? Number(line.item_id) : null,
                uom_id: line.uom_id ? Number(line.uom_id) : null,
                qty_agreed: line.qty_agreed,
                unit_price: line.unit_price,
                min_call_off_qty: line.min_call_off_qty || null,
                overrun_pct: line.overrun_pct || null,
            })),
        }));
        form.submit(agreement ? update(agreement.id) : store(), {
            preserveScroll: true,
        });
    }

    const field = (position: number, name: NumberField, label: string) => (
        <div className="grid gap-1">
            <Label htmlFor={`${name}-${position}`}>{label}</Label>
            <Input
                id={`${name}-${position}`}
                inputMode="decimal"
                value={form.data.lines[position][name]}
                onChange={(event) =>
                    setLine(position, { [name]: event.target.value })
                }
                aria-invalid={Boolean(errors[`lines.${position}.${name}`])}
                className={fieldStyle + ' text-right'}
            />
            <FieldError
                id={`${name}-error-${position}`}
                message={errors[`lines.${position}.${name}`]}
            />
        </div>
    );

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Blanket agreements', href: index().url },
                { label: title },
            ]}
        >
            <PageHeader
                title={title}
                subtitle="One price per item for the period. Only drafts can be edited; activate it to allow call-offs."
            />

            <form onSubmit={save} className="grid gap-6">
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="grid gap-1">
                        <Label htmlFor="supplier">Supplier</Label>
                        <SelectBox
                            id="supplier"
                            value={form.data.supplier_id}
                            placeholder="Choose a supplier"
                            invalid={Boolean(errors.supplier_id)}
                            onChange={(value) => {
                                const supplier = options.suppliers.find(
                                    (row) => String(row.id) === value,
                                );
                                form.setData((data) => ({
                                    ...data,
                                    supplier_id: value,
                                    currency: options.multi_currency
                                        ? (supplier?.currency ?? data.currency)
                                        : 'PHP',
                                }));
                            }}
                            options={options.suppliers.map((supplier) => ({
                                value: String(supplier.id),
                                label: supplier.name,
                            }))}
                        />
                        <FieldError
                            id="supplier-error"
                            message={errors.supplier_id}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="valid_from">Valid from</Label>
                        <Input
                            id="valid_from"
                            type="date"
                            value={form.data.valid_from}
                            onChange={(event) =>
                                form.setData('valid_from', event.target.value)
                            }
                            aria-invalid={Boolean(errors.valid_from)}
                            className={fieldStyle}
                        />
                        <FieldError
                            id="valid_from-error"
                            message={errors.valid_from}
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="valid_to">Valid to</Label>
                        <Input
                            id="valid_to"
                            type="date"
                            value={form.data.valid_to}
                            onChange={(event) =>
                                form.setData('valid_to', event.target.value)
                            }
                            aria-invalid={Boolean(errors.valid_to)}
                            className={fieldStyle}
                        />
                        <FieldError
                            id="valid_to-error"
                            message={errors.valid_to}
                        />
                    </div>
                    {options.multi_currency && (
                        <div className="grid gap-1">
                            <Label htmlFor="currency">Currency</Label>
                            <SelectBox
                                id="currency"
                                value={form.data.currency}
                                onChange={(value) =>
                                    form.setData('currency', value)
                                }
                                options={options.currencies.map((code) => ({
                                    value: code,
                                    label: code,
                                }))}
                            />
                        </div>
                    )}
                </div>

                <section aria-label="Lines" className="grid gap-3">
                    <h2 className="text-lg font-semibold">Items</h2>
                    {form.data.lines.map((line, position) => {
                        const item = itemById.get(line.item_id);

                        return (
                            <div
                                key={position}
                                className="grid items-end gap-3 sm:grid-cols-2 lg:grid-cols-[2fr_1fr_1fr_1fr_1fr_1fr_auto]"
                            >
                                <div className="grid gap-1">
                                    <Label htmlFor={'item-' + position}>
                                        Item
                                    </Label>
                                    <SelectBox
                                        id={'item-' + position}
                                        value={line.item_id}
                                        placeholder="Choose an item"
                                        invalid={Boolean(
                                            errors[`lines.${position}.item_id`],
                                        )}
                                        onChange={(value) =>
                                            setLine(position, {
                                                item_id: value,
                                                uom_id: String(
                                                    itemById.get(value)
                                                        ?.default_uom_id ?? '',
                                                ),
                                            })
                                        }
                                        options={options.items.map((entry) => ({
                                            value: String(entry.id),
                                            label: entry.sku + ' ' + entry.name,
                                        }))}
                                    />
                                    <FieldError
                                        id={'item-error-' + position}
                                        message={
                                            errors[`lines.${position}.item_id`]
                                        }
                                    />
                                </div>
                                <div className="grid gap-1">
                                    <Label htmlFor={'uom-' + position}>
                                        Unit
                                    </Label>
                                    <SelectBox
                                        id={'uom-' + position}
                                        value={line.uom_id}
                                        disabled={!item}
                                        onChange={(value) =>
                                            setLine(position, { uom_id: value })
                                        }
                                        options={(item?.uoms ?? []).map(
                                            (uom) => ({
                                                value: String(uom.id),
                                                label: uom.symbol,
                                            }),
                                        )}
                                    />
                                    <FieldError
                                        id={'uom-error-' + position}
                                        message={
                                            errors[`lines.${position}.uom_id`]
                                        }
                                    />
                                </div>
                                {field(position, 'qty_agreed', 'Agreed qty')}
                                {field(position, 'unit_price', 'Unit price')}
                                {field(
                                    position,
                                    'min_call_off_qty',
                                    'Min call-off',
                                )}
                                {field(position, 'overrun_pct', 'Over-run %')}
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    className="h-10"
                                    disabled={form.data.lines.length === 1}
                                    onClick={() =>
                                        form.setData(
                                            'lines',
                                            form.data.lines.filter(
                                                (_, at) => at !== position,
                                            ),
                                        )
                                    }
                                >
                                    Remove
                                </Button>
                            </div>
                        );
                    })}
                    <FieldError id="lines-error" message={errors.lines} />
                    <div>
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={() =>
                                form.setData('lines', [
                                    ...form.data.lines,
                                    blankLine(),
                                ])
                            }
                        >
                            Add item
                        </Button>
                    </div>
                </section>

                <div className="grid max-w-xl gap-1">
                    <Label htmlFor="notes">Notes</Label>
                    <Input
                        id="notes"
                        value={form.data.notes}
                        onChange={(event) =>
                            form.setData('notes', event.target.value)
                        }
                        className={fieldStyle}
                    />
                </div>

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        Save draft
                    </Button>
                    <Button asChild variant="outline">
                        <a
                            href={
                                agreement ? show(agreement.id).url : index().url
                            }
                        >
                            Cancel
                        </a>
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
