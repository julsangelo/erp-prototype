import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    Card,
    codeCell,
    SetupShell,
    tableHead,
} from '@/components/inventory/settings-nav';
import {
    FieldError,
    fieldStyle,
    SelectBox,
} from '@/components/inventory/shared';
import AccountPicker from '@/components/accounting/account-picker';
import type { ChartOption } from '@/components/accounting/account-picker';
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
import { cn } from '@/lib/utils';
import { index, store, update } from '@/routes/inventory/categories';

type CategoryRow = {
    id: number;
    parent_id: number | null;
    name: string;
    code: string;
    depth: number;
    item_count: number;
    status: string;
};

type AccountKey = 'inventory' | 'cogs' | 'grni' | 'adjustment' | 'loss' | 'wip';

type Selected = {
    id: number;
    name: string;
    code: string;
    parent_id: number | null;
    parent_name: string | null;
    default_costing_method: string | null;
    removal_strategy: string | null;
    default_tracking: string | null;
    shelf_life_days: number | null;
    status: string;
    item_count: number;
} & Record<`${AccountKey}_account`, string | null>;

type AccountRow = {
    role: AccountKey;
    label: string;
    code: string;
    source: 'category' | 'parent' | 'company';
    source_label: string;
};

type Option = { value: string; label: string; available?: boolean };

const ACCOUNT_KEYS: AccountKey[] = [
    'inventory',
    'cogs',
    'grni',
    'adjustment',
    'loss',
    'wip',
];

const INHERIT = 'inherit';

export default function Categories({
    categories,
    selected,
    accounts,
    companyAccounts,
    chartAccounts,
    options,
}: {
    categories: CategoryRow[];
    selected: Selected | null;
    accounts: AccountRow[];
    companyAccounts: { role: AccountKey; label: string; code: string }[];
    chartAccounts: Record<AccountKey, ChartOption[]>;
    options: {
        costingMethods: Option[];
        removalStrategies: Option[];
        trackings: Option[];
    };
}) {
    const [creating, setCreating] = useState(selected === null);
    const current = creating ? null : selected;

    return (
        <SetupShell
            title="Item categories"
            current="categories"
            subtitle="Defaults for costing, removal strategy, tracking and GL accounts, inherited by items."
        >
            <div className="flex flex-col items-start gap-5 lg:flex-row">
                <Card
                    title="Categories"
                    labelledBy="category-list"
                    className="w-full lg:w-72 lg:shrink-0"
                    actions={
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => setCreating(true)}
                        >
                            New
                        </Button>
                    }
                >
                    <nav
                        aria-labelledby="category-list"
                        className="grid gap-0.5"
                    >
                        {categories.map((category) => {
                            const active =
                                !creating && selected?.id === category.id;

                            return (
                                <Link
                                    key={category.id}
                                    href={
                                        index({
                                            query: { category: category.id },
                                        }).url
                                    }
                                    preserveScroll
                                    onClick={() => setCreating(false)}
                                    aria-current={active ? 'page' : undefined}
                                    className={cn(
                                        'flex min-h-8 items-center justify-between gap-2 rounded-md px-2 text-sm',
                                        active
                                            ? 'bg-muted font-semibold'
                                            : 'hover:bg-muted/60',
                                        category.status !== 'active' &&
                                            'text-muted-foreground',
                                    )}
                                    style={{
                                        paddingLeft: 8 + category.depth * 16,
                                    }}
                                >
                                    <span className="truncate">
                                        {category.name}
                                    </span>
                                    <span className="text-xs text-muted-foreground tabular-nums">
                                        {category.item_count}
                                    </span>
                                </Link>
                            );
                        })}
                        {categories.length === 0 && (
                            <p className="text-sm text-muted-foreground">
                                No categories yet.
                            </p>
                        )}
                    </nav>
                </Card>

                <CategoryForm
                    key={current ? current.id : 'new'}
                    category={current}
                    categories={categories}
                    accounts={current ? accounts : []}
                    companyAccounts={companyAccounts}
                    chartAccounts={chartAccounts}
                    options={options}
                    onCancel={() => setCreating(false)}
                />
            </div>
        </SetupShell>
    );
}

function CategoryForm({
    category,
    categories,
    accounts,
    companyAccounts,
    chartAccounts,
    options,
    onCancel,
}: {
    category: Selected | null;
    categories: CategoryRow[];
    accounts: AccountRow[];
    companyAccounts: { role: AccountKey; label: string; code: string }[];
    chartAccounts: Record<AccountKey, ChartOption[]>;
    options: {
        costingMethods: Option[];
        removalStrategies: Option[];
        trackings: Option[];
    };
    onCancel: () => void;
}) {
    const form = useForm({
        name: category?.name ?? '',
        code: category?.code ?? '',
        parent_id: category?.parent_id ? String(category.parent_id) : '',
        default_costing_method: category?.default_costing_method ?? '',
        removal_strategy: category?.removal_strategy ?? '',
        default_tracking: category?.default_tracking ?? '',
        shelf_life_days:
            category?.shelf_life_days === null ||
            category?.shelf_life_days === undefined
                ? ''
                : String(category.shelf_life_days),
        status: category?.status ?? 'active',
        inventory_account: category?.inventory_account ?? '',
        cogs_account: category?.cogs_account ?? '',
        grni_account: category?.grni_account ?? '',
        adjustment_account: category?.adjustment_account ?? '',
        loss_account: category?.loss_account ?? '',
        wip_account: category?.wip_account ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    // A category cannot move under itself or its own sub-categories.
    const excluded = new Set<number>(category ? [category.id] : []);

    for (const row of categories) {
        if (row.parent_id !== null && excluded.has(row.parent_id)) {
            excluded.add(row.id);
        }
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            ...data,
            parent_id: data.parent_id === '' ? null : Number(data.parent_id),
            default_costing_method: data.default_costing_method || null,
            removal_strategy: data.removal_strategy || null,
            default_tracking: data.default_tracking || null,
            shelf_life_days:
                data.shelf_life_days === ''
                    ? null
                    : Number(data.shelf_life_days),
        }));
        form.submit(category ? update(category.id) : store(), {
            preserveScroll: true,
        });
    }

    const select = (
        id: string,
        label: string,
        field:
            | 'default_costing_method'
            | 'removal_strategy'
            | 'default_tracking'
            | 'parent_id',
        choices: Option[],
        inheritLabel: string,
    ) => (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <SelectBox
                id={id}
                value={form.data[field] === '' ? INHERIT : form.data[field]}
                onChange={(value) =>
                    form.setData(field, value === INHERIT ? '' : value)
                }
                options={[
                    { value: INHERIT, label: inheritLabel },
                    ...choices
                        .filter((choice) => choice.available !== false)
                        .map((choice) => ({
                            value: choice.value,
                            label: choice.label,
                        })),
                ]}
                invalid={Boolean(errors[field])}
                className="h-10"
            />
            <FieldError message={errors[field]} />
        </div>
    );

    return (
        <form
            onSubmit={submit}
            noValidate
            className="grid w-full min-w-0 flex-1 gap-5"
        >
            <Card
                title={
                    category
                        ? (category.parent_name
                              ? category.parent_name + ' › '
                              : '') + category.name
                        : 'New category'
                }
                labelledBy="category-policy"
                description={
                    category
                        ? category.item_count +
                          (category.item_count === 1 ? ' item' : ' items') +
                          (category.parent_name
                              ? ' · parent ' + category.parent_name
                              : '')
                        : 'Empty fields inherit from the parent category, then the company settings.'
                }
            >
                <div className="grid grid-cols-[repeat(auto-fit,minmax(190px,1fr))] gap-4">
                    <TextInput
                        id="category-name"
                        label="Name"
                        value={form.data.name}
                        error={errors.name}
                        onChange={(value) => form.setData('name', value)}
                    />
                    <TextInput
                        id="category-code"
                        label="Code"
                        value={form.data.code}
                        error={errors.code}
                        onChange={(value) =>
                            form.setData('code', value.toUpperCase())
                        }
                    />
                    {select(
                        'category-parent',
                        'Parent',
                        'parent_id',
                        categories
                            .filter((row) => !excluded.has(row.id))
                            .map((row) => ({
                                value: String(row.id),
                                label: row.name,
                            })),
                        'None (top level)',
                    )}
                    {select(
                        'category-costing',
                        'Costing method',
                        'default_costing_method',
                        options.costingMethods,
                        'Inherit',
                    )}
                    {select(
                        'category-removal',
                        'Removal strategy',
                        'removal_strategy',
                        options.removalStrategies,
                        'Inherit',
                    )}
                    {select(
                        'category-tracking',
                        'Default tracking',
                        'default_tracking',
                        options.trackings,
                        'Inherit',
                    )}
                    <TextInput
                        id="category-shelf-life"
                        label="Shelf life (days)"
                        value={form.data.shelf_life_days}
                        error={errors.shelf_life_days}
                        inputMode="numeric"
                        onChange={(value) =>
                            form.setData('shelf_life_days', value)
                        }
                    />
                    {category && (
                        <div className="grid content-start gap-1.5">
                            <Label htmlFor="category-status">Status</Label>
                            <SelectBox
                                id="category-status"
                                value={form.data.status}
                                onChange={(value) =>
                                    form.setData('status', value)
                                }
                                options={[
                                    { value: 'active', label: 'Active' },
                                    { value: 'archived', label: 'Inactive' },
                                ]}
                                invalid={Boolean(errors.status)}
                                className="h-10"
                            />
                            <FieldError message={errors.status} />
                        </div>
                    )}
                </div>
                <p className="text-xs text-muted-foreground">
                    Settings resolve company → category → item. Items keep their
                    own costing method once they have a posted move.
                </p>
            </Card>

            <Card
                title="Default GL accounts"
                labelledBy="category-accounts"
                description="Picked from the chart of accounts; the same overrides show in Accounting › Account mapping. Leave an account on Inherit to use the parent's or the company default."
                className="grid-cols-[minmax(0,1fr)]"
            >
                <div className="w-full min-w-0 overflow-hidden rounded-md border border-border">
                    <Table aria-labelledby="category-accounts">
                        <TableHeader className={tableHead}>
                            <TableRow>
                                <TableHead scope="col">Purpose</TableHead>
                                <TableHead scope="col">Account</TableHead>
                                <TableHead scope="col">Source</TableHead>
                                <TableHead scope="col">Set here</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {ACCOUNT_KEYS.map((role) => {
                                const resolved = accounts.find(
                                    (row) => row.role === role,
                                );
                                const fallback = companyAccounts.find(
                                    (row) => row.role === role,
                                );
                                const field = (role +
                                    '_account') as `${AccountKey}_account`;

                                return (
                                    <TableRow key={role}>
                                        <TableCell>
                                            {resolved?.label ?? fallback?.label}
                                        </TableCell>
                                        <TableCell className={codeCell}>
                                            {resolved?.code ?? fallback?.code}
                                        </TableCell>
                                        <TableCell>
                                            <StatusBadge
                                                tone={
                                                    resolved?.source ===
                                                    'category'
                                                        ? 'info'
                                                        : resolved?.source ===
                                                            'parent'
                                                          ? 'draft'
                                                          : 'muted'
                                                }
                                            >
                                                {resolved?.source_label ??
                                                    'Company default'}
                                            </StatusBadge>
                                        </TableCell>
                                        <TableCell>
                                            <Label
                                                htmlFor={'account-' + role}
                                                className="sr-only"
                                            >
                                                {(resolved?.label ??
                                                    fallback?.label) +
                                                    ' account set on this category'}
                                            </Label>
                                            <AccountPicker
                                                id={'account-' + role}
                                                value={form.data[field]}
                                                options={chartAccounts[role]}
                                                noneLabel="Inherit"
                                                invalid={Boolean(errors[field])}
                                                onChange={(code) =>
                                                    form.setData(field, code)
                                                }
                                                className="h-8 w-56 text-xs"
                                            />
                                            <FieldError
                                                message={errors[field]}
                                            />
                                        </TableCell>
                                    </TableRow>
                                );
                            })}
                        </TableBody>
                    </Table>
                </div>
            </Card>

            <div className="flex justify-end gap-2">
                {!category && (
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        onClick={onCancel}
                    >
                        Cancel
                    </Button>
                )}
                <Button type="submit" size="sm" disabled={form.processing}>
                    {form.processing
                        ? 'Saving…'
                        : category
                          ? 'Save'
                          : 'Create category'}
                </Button>
            </div>
        </form>
    );
}

function TextInput({
    id,
    label,
    value,
    onChange,
    error,
    inputMode,
}: {
    id: string;
    label: string;
    value: string;
    onChange: (value: string) => void;
    error?: string;
    inputMode?: 'numeric' | 'text';
}) {
    return (
        <div className="grid content-start gap-1.5">
            <Label htmlFor={id}>{label}</Label>
            <Input
                id={id}
                value={value}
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
