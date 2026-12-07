import { router, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { PageHeader, SelectBox } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { create, index, show, store, update } from '@/routes/purchasing/rfqs';
import type { RfqFormProps } from '@/types/sourcing';
import FieldError from '../field-error';
import { fieldStyle } from '../format';

type LineForm = {
    request_line_id: number | null;
    item_id: string;
    description: string;
    qty: string;
    uom_id: string;
};

type Values = {
    request_id: number | null;
    reply_by: string;
    currency: string;
    notes: string;
    supplier_ids: string[];
    lines: LineForm[];
};

const NONE = 'none';

const blankLine = (): LineForm => ({
    request_line_id: null,
    item_id: '',
    description: '',
    qty: '',
    uom_id: '',
});

export default function RfqForm({
    rfq,
    prefill,
    requests,
    options,
}: RfqFormProps) {
    const itemById = new Map(
        options.items.map((item) => [String(item.id), item]),
    );
    const startLines: {
        request_line_id?: number | null;
        item_id: number;
        description?: string | null;
        qty: string;
        uom_id: number;
    }[] = rfq?.lines ?? prefill?.lines ?? [];
    const form = useForm<Values>({
        request_id: rfq?.request_id ?? prefill?.request.id ?? null,
        reply_by: rfq?.reply_by ?? '',
        currency: rfq?.currency ?? 'PHP',
        notes: rfq?.notes ?? '',
        supplier_ids: (rfq?.supplier_ids ?? []).map(String),
        lines:
            startLines.length > 0
                ? startLines.map((line) => ({
                      request_line_id: line.request_line_id ?? null,
                      item_id: String(line.item_id),
                      description: line.description ?? '',
                      qty: line.qty,
                      uom_id: String(line.uom_id),
                  }))
                : [blankLine()],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const title = rfq ? 'Edit ' + rfq.number : 'New quotation request';

    function setLine(position: number, change: Partial<LineForm>) {
        form.setData(
            'lines',
            form.data.lines.map((line, at) =>
                at === position ? { ...line, ...change } : line,
            ),
        );
    }

    function toggleSupplier(id: string) {
        form.setData(
            'supplier_ids',
            form.data.supplier_ids.includes(id)
                ? form.data.supplier_ids.filter((value) => value !== id)
                : [...form.data.supplier_ids, id],
        );
    }

    function save(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            request_id: data.request_id,
            reply_by: data.reply_by || null,
            currency: options.multi_currency ? data.currency : null,
            notes: data.notes || null,
            supplier_ids: data.supplier_ids.map(Number),
            lines: data.lines.map((line) => ({
                request_line_id: line.request_line_id,
                item_id: line.item_id ? Number(line.item_id) : null,
                description: line.description || null,
                qty: line.qty,
                uom_id: line.uom_id ? Number(line.uom_id) : null,
            })),
        }));
        form.submit(rfq ? update(rfq.id) : store(), { preserveScroll: true });
    }

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'RFQs', href: index().url },
                { label: title },
            ]}
        >
            <PageHeader
                title={title}
                subtitle={
                    prefill
                        ? 'From purchase request ' + prefill.request.number
                        : 'Choose the items and the suppliers to ask.'
                }
            />

            {!rfq && !prefill && requests.length > 0 && (
                <div className="grid max-w-sm gap-1">
                    <Label htmlFor="from-request">
                        Start from an approved purchase request
                    </Label>
                    <SelectBox
                        id="from-request"
                        value={NONE}
                        onChange={(value) =>
                            value !== NONE &&
                            router.get(
                                create({ query: { request: value } }).url,
                            )
                        }
                        options={[
                            { value: NONE, label: 'Enter lines manually' },
                            ...requests.map((request) => ({
                                value: String(request.id),
                                label: request.number,
                            })),
                        ]}
                    />
                </div>
            )}

            <form onSubmit={save} className="grid gap-6">
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div className="grid gap-1">
                        <Label htmlFor="reply_by">Replies by</Label>
                        <Input
                            id="reply_by"
                            type="date"
                            value={form.data.reply_by}
                            onChange={(event) =>
                                form.setData('reply_by', event.target.value)
                            }
                            className={fieldStyle}
                        />
                        <FieldError
                            id="reply_by-error"
                            message={errors.reply_by}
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
                    <div className="grid gap-1 sm:col-span-2">
                        <Label htmlFor="notes">Notes to suppliers</Label>
                        <Input
                            id="notes"
                            value={form.data.notes}
                            onChange={(event) =>
                                form.setData('notes', event.target.value)
                            }
                            className={fieldStyle}
                        />
                    </div>
                </div>

                <section aria-label="Items" className="grid gap-3">
                    <h2 className="text-lg font-semibold">Items</h2>
                    {form.data.lines.map((line, position) => {
                        const item = itemById.get(line.item_id);

                        return (
                            <div
                                key={position}
                                className="grid items-end gap-3 sm:grid-cols-[2fr_1fr_1fr_auto]"
                            >
                                <div className="grid gap-1">
                                    <Label htmlFor={'item-' + position}>
                                        Item
                                    </Label>
                                    <SelectBox
                                        id={'item-' + position}
                                        value={line.item_id}
                                        placeholder="Choose an item"
                                        disabled={line.request_line_id !== null}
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
                                    <Label htmlFor={'qty-' + position}>
                                        Qty
                                    </Label>
                                    <Input
                                        id={'qty-' + position}
                                        inputMode="decimal"
                                        value={line.qty}
                                        onChange={(event) =>
                                            setLine(position, {
                                                qty: event.target.value,
                                            })
                                        }
                                        aria-invalid={Boolean(
                                            errors[`lines.${position}.qty`],
                                        )}
                                        className={fieldStyle + ' text-right'}
                                    />
                                    <FieldError
                                        id={'qty-error-' + position}
                                        message={
                                            errors[`lines.${position}.qty`]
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
                                {line.request_line_id === null && (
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
                                )}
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

                <section aria-label="Suppliers" className="grid gap-2">
                    <h2 className="text-lg font-semibold">Suppliers to ask</h2>
                    <div className="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        {options.suppliers.map((supplier) => (
                            <label
                                key={supplier.id}
                                className="flex items-center gap-2 text-sm"
                            >
                                <input
                                    type="checkbox"
                                    checked={form.data.supplier_ids.includes(
                                        String(supplier.id),
                                    )}
                                    onChange={() =>
                                        toggleSupplier(String(supplier.id))
                                    }
                                />
                                {supplier.name}
                            </label>
                        ))}
                    </div>
                    <FieldError
                        id="suppliers-error"
                        message={errors.supplier_ids}
                    />
                </section>

                <div className="flex gap-2">
                    <Button type="submit" disabled={form.processing}>
                        Save draft
                    </Button>
                    <Button asChild variant="outline">
                        <a href={rfq ? show(rfq.id).url : index().url}>
                            Cancel
                        </a>
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
