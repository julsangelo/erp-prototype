import { useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    SelectBox,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { FamilyDetail, FamilyOptions } from '@/types/inventory';

type FamilyFormData = {
    code: string;
    name: string;
    item_class: string;
    category_id: string;
    base_uom_id: string;
    tracking: string;
    removal_strategy: string;
    status: string;
};

/** Create or edit a family's shared defaults. `action` returns the Wayfinder route for the submit. */
export default function FamilyForm({
    family,
    options,
    action,
    submitLabel,
    onDone,
}: {
    family: FamilyDetail | null;
    options: FamilyOptions;
    action: () => { url: string; method: 'post' | 'put' };
    submitLabel: string;
    onDone?: () => void;
}) {
    const form = useForm<FamilyFormData>({
        code: family?.code ?? '',
        name: family?.name ?? '',
        item_class: family?.item_class ?? 'finished_good',
        category_id: family?.category_id ? String(family.category_id) : '',
        base_uom_id: family ? String(family.base_uom_id) : '',
        tracking: family?.tracking ?? 'none',
        removal_strategy: family?.removal_strategy ?? 'fifo',
        status: family?.status ?? 'active',
    });
    const { data, errors } = form;

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((values) => ({
            ...values,
            category_id: values.category_id || null,
        }));
        form.submit(action(), { preserveScroll: true, onSuccess: onDone });
    }

    const text = (id: 'code' | 'name', label: string) => (
        <div className="grid gap-1.5">
            <Label htmlFor={'family-' + id}>{label}</Label>
            <Input
                id={'family-' + id}
                value={data[id]}
                aria-invalid={Boolean(errors[id])}
                onChange={(event) => form.setData(id, event.target.value)}
                className={fieldStyle}
            />
            <FieldError message={errors[id]} />
        </div>
    );

    const select = (
        id: keyof FamilyFormData,
        label: string,
        choices: { value: string; label: string }[],
        placeholder?: string,
    ) => (
        <div className="grid gap-1.5">
            <Label htmlFor={'family-' + id}>{label}</Label>
            <SelectBox
                id={'family-' + id}
                value={data[id]}
                options={choices}
                placeholder={placeholder}
                invalid={Boolean(errors[id])}
                onChange={(value) => form.setData(id, value)}
            />
            <FieldError message={errors[id]} />
        </div>
    );

    return (
        <form onSubmit={submit} noValidate className="grid gap-4">
            <div className="grid gap-3 sm:grid-cols-2">
                {text('code', 'Family code')}
                {text('name', 'Name')}
                {select('item_class', 'Item class', options.itemClasses)}
                {select(
                    'category_id',
                    'Category',
                    [
                        { value: '', label: 'No category' },
                        ...options.categories.map((category) => ({
                            value: String(category.id),
                            label: category.name,
                        })),
                    ],
                    'No category',
                )}
                {select(
                    'base_uom_id',
                    'Base unit',
                    options.uoms.map((uom) => ({
                        value: String(uom.id),
                        label: uom.name + ' (' + uom.symbol + ')',
                    })),
                    'Select a unit',
                )}
                {select('tracking', 'Tracking', options.trackings)}
                {select(
                    'removal_strategy',
                    'Removal strategy',
                    options.removalStrategies,
                )}
                {family &&
                    select('status', 'Status', [
                        { value: 'active', label: 'Active' },
                        { value: 'archived', label: 'Archived' },
                    ])}
            </div>
            <div className="flex justify-end">
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing ? 'Saving…' : submitLabel}
                </Button>
            </div>
        </form>
    );
}
