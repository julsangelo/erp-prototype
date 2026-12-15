import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { index, store } from '@/routes/accounting/recost';
import type { Option } from '@/types/inventory';

type ItemOption = {
    id: number;
    sku: string;
    name: string;
    costing: string;
    moving_average: boolean;
};

const NO_CATEGORY = 'none';

export default function RecostJobsCreate({
    items,
    categories,
    horizonDays,
    earliest,
    today,
}: {
    items: ItemOption[];
    categories: Option[];
    horizonDays: number;
    earliest: string;
    today: string;
}) {
    const [search, setSearch] = useState('');
    const form = useForm<{
        from_date: string;
        item_ids: number[];
        category_id: string;
    }>({
        from_date: '',
        item_ids: [],
        category_id: NO_CATEGORY,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const term = search.trim().toLowerCase();
    const shown = items.filter(
        (item) =>
            term === '' ||
            item.sku.toLowerCase().includes(term) ||
            item.name.toLowerCase().includes(term),
    );

    function toggle(id: number, on: boolean) {
        form.setData(
            'item_ids',
            on
                ? [...form.data.item_ids, id]
                : form.data.item_ids.filter((value) => value !== id),
        );
        form.clearErrors('item_ids');
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            from_date: data.from_date,
            item_ids: data.item_ids,
            category_id:
                data.category_id === NO_CATEGORY
                    ? null
                    : Number(data.category_id),
        }));
        form.submit(store());
    }

    return (
        <AppLayout
            title="New recost job"
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'Recost jobs', href: index().url },
                { label: 'New recost job' },
            ]}
        >
            <PageHeader
                title="New recost job"
                subtitle="Pick items or a category and the day to replay from. The preview replays each moving-average item's moves in date order and shows the outbound moves whose cost changes. Nothing is posted."
            />
            <form
                onSubmit={submit}
                noValidate
                className="grid max-w-3xl gap-5 rounded-md border border-border p-5"
            >
                <div className="grid max-w-xs gap-1.5">
                    <Label htmlFor="from_date">From date</Label>
                    <Input
                        id="from_date"
                        type="date"
                        min={earliest}
                        max={today}
                        className={fieldStyle}
                        value={form.data.from_date}
                        onChange={(event) => {
                            form.setData('from_date', event.target.value);
                            form.clearErrors('from_date');
                        }}
                        aria-invalid={!!errors.from_date}
                        aria-describedby="from_date-help"
                    />
                    <p
                        id="from_date-help"
                        className="text-xs text-muted-foreground"
                    >
                        At most {horizonDays} days back. Older corrections need
                        a manual adjustment.
                    </p>
                    <FieldError message={errors.from_date} />
                </div>

                <div className="grid max-w-md gap-1.5">
                    <Label htmlFor="category_id">Category (optional)</Label>
                    <SelectBox
                        id="category_id"
                        value={form.data.category_id}
                        onChange={(value) => {
                            form.setData('category_id', value);
                            form.clearErrors('item_ids');
                        }}
                        options={[
                            { value: NO_CATEGORY, label: 'No category' },
                            ...categories,
                        ]}
                    />
                    <p className="text-xs text-muted-foreground">
                        Adds every stock item of the category and its
                        sub-categories.
                    </p>
                </div>

                <fieldset className="grid gap-2">
                    <legend className="mb-1 text-sm font-medium">
                        Items{' '}
                        <span className="font-normal text-muted-foreground">
                            ({form.data.item_ids.length} picked, at most 50 per
                            job)
                        </span>
                    </legend>
                    <Input
                        type="search"
                        aria-label="Search items"
                        placeholder="Search SKU or name"
                        className={fieldStyle + ' max-w-md'}
                        value={search}
                        onChange={(event) => setSearch(event.target.value)}
                    />
                    <div className="max-h-80 overflow-y-auto rounded-md border border-border">
                        {shown.map((item) => (
                            <label
                                key={item.id}
                                className="flex items-center gap-3 border-t border-border/60 px-3 py-2 text-sm first:border-t-0"
                            >
                                <input
                                    type="checkbox"
                                    className="size-4"
                                    checked={form.data.item_ids.includes(
                                        item.id,
                                    )}
                                    onChange={(event) =>
                                        toggle(item.id, event.target.checked)
                                    }
                                />
                                <span className="font-mono text-xs">
                                    {item.sku}
                                </span>
                                <span className="min-w-0 flex-1 truncate">
                                    {item.name}
                                </span>
                                <span
                                    className={
                                        'text-xs ' +
                                        (item.moving_average
                                            ? 'text-muted-foreground'
                                            : 'text-amber-700 dark:text-amber-300')
                                    }
                                >
                                    {item.costing}
                                    {!item.moving_average && ' (skipped)'}
                                </span>
                            </label>
                        ))}
                        {shown.length === 0 && (
                            <p className="px-3 py-6 text-center text-sm text-muted-foreground">
                                No items match.
                            </p>
                        )}
                    </div>
                    <FieldError message={errors.item_ids} />
                </fieldset>

                <div>
                    <Button type="submit" disabled={form.processing}>
                        {form.processing ? 'Building…' : 'Build preview'}
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}
