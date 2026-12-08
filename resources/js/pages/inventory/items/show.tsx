import { Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode, SubmitEvent } from 'react';
import {
    ConfirmButton,
    FieldError,
    fieldStyle,
    invalidLabel,
    numCell,
    PageHeader,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { money, qty } from '@/lib/inventory-format';
import { useCan, useFeature } from '@/lib/permissions';
import { show as showDocument } from '@/routes/inventory/documents';
import { show as showFamily } from '@/routes/inventory/families';
import { archive, index, store, update } from '@/routes/inventory/items';
import {
    create as createBom,
    show as showBom,
} from '@/routes/manufacturing/boms';
import { create as createOrder } from '@/routes/manufacturing/orders';
import type { ItemShow } from '@/types/inventory';

type TabKey =
    | 'general'
    | 'units'
    | 'inventory'
    | 'purchasing'
    | 'sales'
    | 'manufacturing';

type ItemForm = {
    sku: string;
    name: string;
    description: string;
    type: string;
    item_class: string;
    category_id: string;
    base_uom_id: string;
    purchase_uom_id: string;
    sales_uom_id: string;
    tracking: string;
    has_expiry: boolean;
    shelf_life_days: string;
    expiry_alert_days: string;
    removal_strategy: string;
    costing_method: string;
    standard_cost: string;
    is_purchasable: boolean;
    is_sellable: boolean;
    is_manufactured: boolean;
    qc_required: boolean;
    barcode: string;
};

const lockNote = 'Locked after the first stock movement.';

function Field({
    id,
    label,
    error,
    note,
    children,
}: {
    id: string;
    label: string;
    error?: string;
    note?: ReactNode;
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
            {note && (
                <p id={id + '-note'} className="text-xs text-muted-foreground">
                    {note}
                </p>
            )}
            <FieldError id={id + '-error'} message={error} />
        </div>
    );
}

function Check({
    id,
    label,
    checked,
    onChange,
}: {
    id: string;
    label: string;
    checked: boolean;
    onChange: (value: boolean) => void;
}) {
    return (
        <div className="flex items-center justify-between gap-4 rounded-md border border-border px-4 py-3">
            <Label htmlFor={id} className="font-medium">
                {label}
            </Label>
            <Switch id={id} checked={checked} onCheckedChange={onChange} />
        </div>
    );
}

export default function ItemShowPage({
    item,
    options,
    onHandByLocation,
    totals,
    valuation,
    reorderRule,
    stockCard,
    bom,
    family,
}: ItemShow) {
    const can = useCan();
    const hasFeature = useFeature();
    const canManage = can('inventory.items.manage');
    const [tab, setTab] = useState<TabKey>('general');
    const locks = item?.locks ?? {
        base_uom: false,
        costing: false,
        tracking: false,
    };

    const form = useForm<ItemForm>({
        sku: item?.sku ?? '',
        name: item?.name ?? '',
        description: item?.description ?? '',
        type: item?.type ?? 'stockable',
        item_class: item?.item_class ?? options.itemClasses[0]?.value ?? '',
        category_id: item?.category_id ? String(item.category_id) : '',
        base_uom_id: item?.base_uom_id ? String(item.base_uom_id) : '',
        purchase_uom_id: item?.purchase_uom_id
            ? String(item.purchase_uom_id)
            : '',
        sales_uom_id: item?.sales_uom_id ? String(item.sales_uom_id) : '',
        tracking: item?.tracking ?? 'none',
        has_expiry: item?.has_expiry ?? false,
        shelf_life_days: item?.shelf_life_days?.toString() ?? '',
        expiry_alert_days: item?.expiry_alert_days?.toString() ?? '',
        removal_strategy: item?.removal_strategy ?? 'fifo',
        costing_method:
            item?.costing_method ?? options.costingMethods[0]?.value ?? '',
        standard_cost: item?.standard_cost ?? '',
        is_purchasable: item?.is_purchasable ?? true,
        is_sellable: item?.is_sellable ?? false,
        is_manufactured: item?.is_manufactured ?? false,
        qc_required: item?.qc_required ?? false,
        barcode: item?.barcode ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const archiveError = (usePage().props.errors as Record<string, string>)
        .item;
    const data = form.data;
    const stockable = data.type === 'stockable';
    const lotsOn = hasFeature('lots');
    const trackingOptions = options.trackings.filter(
        (option) =>
            option.value === 'none' ||
            (option.value === 'lot' && lotsOn) ||
            (option.value === 'serial' && hasFeature('serials')),
    );
    const showLot = stockable && lotsOn && data.tracking !== 'none';
    const showExpiry = showLot && hasFeature('expiry');
    const multiUom = hasFeature('multi_uom');
    const costsVisible = valuation !== null || can('inventory.costs.view');

    const tabs: { key: TabKey; label: string }[] = [
        { key: 'general', label: 'General' },
        { key: 'units', label: 'Units' },
        ...(stockable
            ? [{ key: 'inventory' as const, label: 'Inventory' }]
            : []),
        { key: 'purchasing', label: 'Purchasing' },
        { key: 'sales', label: 'Sales' },
        ...(hasFeature('manufacturing')
            ? [{ key: 'manufacturing' as const, label: 'Manufacturing' }]
            : []),
    ];
    const activeTab = tabs.some((entry) => entry.key === tab) ? tab : 'general';

    function set<K extends keyof ItemForm>(key: K, value: ItemForm[K]) {
        form.setData((previous) => ({ ...previous, [key]: value }));
        form.clearErrors(key);
    }

    function text(key: keyof ItemForm, id = key as string) {
        return {
            id,
            name: key as string,
            value: data[key] as string,
            disabled: !canManage,
            className: fieldStyle,
            'aria-invalid': Boolean(errors[key]),
            onChange: (event: { target: { value: string } }) =>
                set(key, event.target.value as never),
        };
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.transform((values) => ({
            ...values,
            description: values.description || null,
            category_id: values.category_id || null,
            base_uom_id: values.base_uom_id || null,
            purchase_uom_id: values.purchase_uom_id || null,
            sales_uom_id: values.sales_uom_id || null,
            shelf_life_days: values.shelf_life_days || null,
            expiry_alert_days: values.expiry_alert_days || null,
            standard_cost: values.standard_cost || null,
            barcode: values.barcode || null,
            has_expiry: showExpiry ? values.has_expiry : false,
        }));
        form.submit(item ? update(item.id) : store(), { preserveScroll: true });
    }

    const uomOptions = options.uoms.map((uom) => ({
        value: String(uom.id),
        label: uom.name + ' (' + uom.symbol + ')',
    }));
    const categoryOptions = options.categories.map((category) => ({
        value: String(category.id),
        label: category.name,
    }));

    return (
        <AppLayout
            title={item ? item.name : 'New item'}
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Items', href: index().url },
                { label: item ? item.sku : 'New item' },
            ]}
        >
            <form onSubmit={submit} noValidate className="grid max-w-5xl gap-6">
                <PageHeader
                    title={item ? item.name : 'New item'}
                    subtitle={
                        item ? (
                            <>
                                <span className="font-mono">{item.sku}</span>
                                {family && (
                                    <span className="ml-2">
                                        Variant of{' '}
                                        <Link
                                            href={showFamily(family.id).url}
                                            className="underline"
                                        >
                                            {family.name}
                                        </Link>
                                        {family.variant_label &&
                                            ' · ' + family.variant_label}
                                    </span>
                                )}
                                {item.status !== 'active' && (
                                    <StatusBadge tone="muted" className="ml-2">
                                        Archived
                                    </StatusBadge>
                                )}
                            </>
                        ) : (
                            'Set up the item, its units and how it is stocked.'
                        )
                    }
                    actions={
                        <>
                            <Button asChild variant="outline" size="sm">
                                <Link href={index().url}>Back to items</Link>
                            </Button>
                            {item && canManage && item.status === 'active' && (
                                <ConfirmButton
                                    label="Archive"
                                    variant="outline"
                                    title="Archive this item?"
                                    description="Archived items cannot be used on new documents. Stock history is kept."
                                    onConfirm={() =>
                                        router.post(archive(item.id))
                                    }
                                />
                            )}
                            {canManage && (
                                <Button
                                    type="submit"
                                    size="sm"
                                    disabled={form.processing}
                                >
                                    {form.processing
                                        ? 'Saving…'
                                        : item
                                          ? 'Save changes'
                                          : 'Create item'}
                                </Button>
                            )}
                        </>
                    }
                />

                {archiveError && (
                    <p
                        role="alert"
                        className="rounded-md border border-destructive/30 bg-destructive/5 px-4 py-3 text-sm text-destructive"
                    >
                        {archiveError}
                    </p>
                )}

                <TabBar
                    label="Item sections"
                    tabs={tabs}
                    value={activeTab}
                    onChange={setTab}
                />

                {activeTab === 'general' && (
                    <section
                        id="panel-general"
                        role="tabpanel"
                        aria-labelledby="tab-general"
                        className="grid grid-cols-[repeat(auto-fit,minmax(240px,1fr))] gap-4"
                    >
                        <Field id="sku" label="SKU" error={errors.sku}>
                            <Input {...text('sku')} maxLength={64} />
                        </Field>
                        <Field id="name" label="Name" error={errors.name}>
                            <Input {...text('name')} maxLength={255} />
                        </Field>
                        <Field id="type" label="Item type" error={errors.type}>
                            <SelectBox
                                id="type"
                                className={fieldStyle}
                                value={data.type}
                                disabled={!canManage}
                                options={options.itemTypes}
                                onChange={(value) => set('type', value)}
                            />
                        </Field>
                        <Field
                            id="item_class"
                            label="Item class"
                            error={errors.item_class}
                        >
                            <SelectBox
                                id="item_class"
                                className={fieldStyle}
                                value={data.item_class}
                                disabled={!canManage}
                                options={options.itemClasses}
                                onChange={(value) => set('item_class', value)}
                            />
                        </Field>
                        <Field
                            id="category_id"
                            label="Category"
                            error={errors.category_id}
                        >
                            <SelectBox
                                id="category_id"
                                className={fieldStyle}
                                value={data.category_id}
                                disabled={!canManage}
                                placeholder="Select a category"
                                options={categoryOptions}
                                onChange={(value) => set('category_id', value)}
                            />
                        </Field>
                        <Field
                            id="barcode"
                            label="Barcode"
                            error={errors.barcode}
                        >
                            <Input {...text('barcode')} maxLength={64} />
                        </Field>
                        <div className="sm:col-span-full">
                            <Field
                                id="description"
                                label="Description"
                                error={errors.description}
                            >
                                <Input
                                    {...text('description')}
                                    maxLength={1000}
                                />
                            </Field>
                        </div>
                        <div className="grid gap-3 sm:col-span-full sm:grid-cols-2">
                            <Check
                                id="is_purchasable"
                                label="Can be purchased"
                                checked={data.is_purchasable}
                                onChange={(value) =>
                                    set('is_purchasable', value)
                                }
                            />
                            <Check
                                id="is_sellable"
                                label="Can be sold"
                                checked={data.is_sellable}
                                onChange={(value) => set('is_sellable', value)}
                            />
                        </div>
                    </section>
                )}

                {activeTab === 'units' && (
                    <section
                        id="panel-units"
                        role="tabpanel"
                        aria-labelledby="tab-units"
                        className="grid grid-cols-[repeat(auto-fit,minmax(240px,1fr))] gap-4"
                    >
                        <Field
                            id="base_uom_id"
                            label="Base unit"
                            error={errors.base_uom_id}
                            note={
                                locks.base_uom
                                    ? lockNote
                                    : 'All quantities are kept in this unit.'
                            }
                        >
                            <SelectBox
                                id="base_uom_id"
                                className={fieldStyle}
                                value={data.base_uom_id}
                                disabled={!canManage || locks.base_uom}
                                placeholder="Select a unit"
                                options={uomOptions}
                                onChange={(value) => set('base_uom_id', value)}
                            />
                        </Field>
                        {multiUom && (
                            <>
                                <Field
                                    id="purchase_uom_id"
                                    label="Purchase unit"
                                    error={errors.purchase_uom_id}
                                >
                                    <SelectBox
                                        id="purchase_uom_id"
                                        className={fieldStyle}
                                        value={data.purchase_uom_id}
                                        disabled={!canManage}
                                        placeholder="Same as base"
                                        options={uomOptions}
                                        onChange={(value) =>
                                            set('purchase_uom_id', value)
                                        }
                                    />
                                </Field>
                                <Field
                                    id="sales_uom_id"
                                    label="Sales unit"
                                    error={errors.sales_uom_id}
                                >
                                    <SelectBox
                                        id="sales_uom_id"
                                        className={fieldStyle}
                                        value={data.sales_uom_id}
                                        disabled={!canManage}
                                        placeholder="Same as base"
                                        options={uomOptions}
                                        onChange={(value) =>
                                            set('sales_uom_id', value)
                                        }
                                    />
                                </Field>
                            </>
                        )}
                    </section>
                )}

                {activeTab === 'inventory' && stockable && (
                    <section
                        id="panel-inventory"
                        role="tabpanel"
                        aria-labelledby="tab-inventory"
                        className="grid gap-6"
                    >
                        <div className="grid grid-cols-[repeat(auto-fit,minmax(240px,1fr))] gap-4">
                            <Field
                                id="tracking"
                                label="Tracking"
                                error={errors.tracking}
                                note={locks.tracking ? lockNote : undefined}
                            >
                                <SelectBox
                                    id="tracking"
                                    className={fieldStyle}
                                    value={data.tracking}
                                    disabled={!canManage || locks.tracking}
                                    options={trackingOptions}
                                    onChange={(value) => set('tracking', value)}
                                />
                            </Field>
                            <Field
                                id="costing_method"
                                label="Costing method"
                                error={errors.costing_method}
                                note={locks.costing ? lockNote : undefined}
                            >
                                <SelectBox
                                    id="costing_method"
                                    className={fieldStyle}
                                    value={data.costing_method}
                                    disabled={!canManage || locks.costing}
                                    options={options.costingMethods}
                                    onChange={(value) =>
                                        set('costing_method', value)
                                    }
                                />
                            </Field>
                            {costsVisible && (
                                <Field
                                    id="standard_cost"
                                    label="Standard cost"
                                    error={errors.standard_cost}
                                    note={
                                        data.costing_method === 'standard'
                                            ? 'Receipts and output post at this cost. Changing it revalues the stock on hand (journal against 5189).'
                                            : undefined
                                    }
                                >
                                    <Input
                                        {...text('standard_cost')}
                                        type="number"
                                        inputMode="decimal"
                                        min={0}
                                        step="0.000001"
                                    />
                                </Field>
                            )}
                            {showLot && (
                                <Field
                                    id="removal_strategy"
                                    label="Removal strategy"
                                    error={errors.removal_strategy}
                                >
                                    <SelectBox
                                        id="removal_strategy"
                                        className={fieldStyle}
                                        value={data.removal_strategy}
                                        disabled={!canManage}
                                        options={options.removalStrategies}
                                        onChange={(value) =>
                                            set('removal_strategy', value)
                                        }
                                    />
                                </Field>
                            )}
                        </div>
                        {showExpiry && (
                            <div className="grid grid-cols-[repeat(auto-fit,minmax(240px,1fr))] gap-4">
                                <Check
                                    id="has_expiry"
                                    label="Has an expiry date"
                                    checked={data.has_expiry}
                                    onChange={(value) =>
                                        set('has_expiry', value)
                                    }
                                />
                                {data.has_expiry && (
                                    <>
                                        <Field
                                            id="shelf_life_days"
                                            label="Shelf life (days)"
                                            error={errors.shelf_life_days}
                                        >
                                            <Input
                                                {...text('shelf_life_days')}
                                                type="number"
                                                min={1}
                                                step={1}
                                            />
                                        </Field>
                                        <Field
                                            id="expiry_alert_days"
                                            label="Alert before expiry (days)"
                                            error={errors.expiry_alert_days}
                                        >
                                            <Input
                                                {...text('expiry_alert_days')}
                                                type="number"
                                                min={0}
                                                step={1}
                                            />
                                        </Field>
                                    </>
                                )}
                            </div>
                        )}
                        {hasFeature('quality_hold') && showLot && (
                            <Check
                                id="qc_required"
                                label="New lots start in quality hold"
                                checked={data.qc_required}
                                onChange={(value) => set('qc_required', value)}
                            />
                        )}

                        {item && totals && (
                            <div className="grid gap-4 lg:grid-cols-2">
                                <section
                                    aria-labelledby="stock-summary"
                                    className="grid content-start gap-2"
                                >
                                    <h2
                                        id="stock-summary"
                                        className="text-[15px] font-semibold"
                                    >
                                        Stock summary
                                    </h2>
                                    <dl className="grid grid-cols-3 gap-3 rounded-lg border border-border p-4 text-sm">
                                        <div>
                                            <dt className="text-xs text-muted-foreground">
                                                On hand
                                            </dt>
                                            <dd className="font-semibold tabular-nums">
                                                {qty(totals.on_hand)}{' '}
                                                {totals.uom}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-xs text-muted-foreground">
                                                Reserved
                                            </dt>
                                            <dd className="font-semibold tabular-nums">
                                                {qty(totals.reserved)}{' '}
                                                {totals.uom}
                                            </dd>
                                        </div>
                                        <div>
                                            <dt className="text-xs text-muted-foreground">
                                                Available
                                            </dt>
                                            <dd className="font-semibold tabular-nums">
                                                {qty(totals.available)}{' '}
                                                {totals.uom}
                                            </dd>
                                        </div>
                                        {valuation && (
                                            <>
                                                <div className="col-span-3 border-t border-border pt-3 sm:col-span-1 sm:border-t-0 sm:pt-0">
                                                    <dt className="text-xs text-muted-foreground">
                                                        Average cost
                                                    </dt>
                                                    <dd className="font-semibold tabular-nums">
                                                        {money(
                                                            valuation.average_cost,
                                                        )}
                                                    </dd>
                                                </div>
                                                <div>
                                                    <dt className="text-xs text-muted-foreground">
                                                        Stock value
                                                    </dt>
                                                    <dd className="font-semibold tabular-nums">
                                                        {money(
                                                            valuation.stock_value,
                                                        )}
                                                    </dd>
                                                </div>
                                            </>
                                        )}
                                    </dl>
                                    <ul className="grid gap-1 text-sm">
                                        {onHandByLocation.map((row) => (
                                            <li
                                                key={row.location}
                                                className="flex justify-between border-b border-border/60 py-1"
                                            >
                                                <span>{row.location}</span>
                                                <span className="tabular-nums">
                                                    {qty(row.qty)}
                                                </span>
                                            </li>
                                        ))}
                                    </ul>
                                </section>
                                <section
                                    aria-labelledby="reorder-rule"
                                    className="grid content-start gap-2"
                                >
                                    <h2
                                        id="reorder-rule"
                                        className="text-[15px] font-semibold"
                                    >
                                        Reorder rule
                                    </h2>
                                    {reorderRule ? (
                                        <dl className="grid grid-cols-2 gap-3 rounded-lg border border-border p-4 text-sm">
                                            <div>
                                                <dt className="text-xs text-muted-foreground">
                                                    Minimum
                                                </dt>
                                                <dd className="tabular-nums">
                                                    {qty(reorderRule.min_qty)}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt className="text-xs text-muted-foreground">
                                                    Maximum
                                                </dt>
                                                <dd className="tabular-nums">
                                                    {qty(reorderRule.max_qty)}
                                                </dd>
                                            </div>
                                            <div>
                                                <dt className="text-xs text-muted-foreground">
                                                    Replenish by
                                                </dt>
                                                <dd>
                                                    {reorderRule.replenish_by}
                                                </dd>
                                            </div>
                                            {reorderRule.warehouse && (
                                                <div>
                                                    <dt className="text-xs text-muted-foreground">
                                                        Warehouse
                                                    </dt>
                                                    <dd>
                                                        {reorderRule.warehouse}
                                                    </dd>
                                                </div>
                                            )}
                                        </dl>
                                    ) : (
                                        <p className="text-sm text-muted-foreground">
                                            No reorder rule set.
                                        </p>
                                    )}
                                </section>
                            </div>
                        )}
                    </section>
                )}

                {activeTab === 'purchasing' && (
                    <section
                        id="panel-purchasing"
                        role="tabpanel"
                        aria-labelledby="tab-purchasing"
                        className="grid gap-3 text-sm text-muted-foreground"
                    >
                        <p>
                            {data.is_purchasable
                                ? 'This item can be bought and received on goods receipts.'
                                : 'This item is not purchasable. Turn on "Can be purchased" in General.'}
                        </p>
                    </section>
                )}

                {activeTab === 'sales' && (
                    <section
                        id="panel-sales"
                        role="tabpanel"
                        aria-labelledby="tab-sales"
                        className="grid gap-3 text-sm text-muted-foreground"
                    >
                        <p>
                            {data.is_sellable
                                ? 'This item can be sold and delivered to customers.'
                                : 'This item is not sellable. Turn on "Can be sold" in General.'}
                        </p>
                    </section>
                )}

                {activeTab === 'manufacturing' && (
                    <section
                        id="panel-manufacturing"
                        role="tabpanel"
                        aria-labelledby="tab-manufacturing"
                        className="grid gap-3"
                    >
                        <Check
                            id="is_manufactured"
                            label="Manufactured in-house"
                            checked={data.is_manufactured}
                            onChange={(value) => set('is_manufactured', value)}
                        />
                        {bom ? (
                            <div className="flex flex-wrap items-center justify-between gap-3 text-sm">
                                <p>
                                    Default BOM{' '}
                                    <Link
                                        href={showBom(bom.id).url}
                                        className="font-medium underline-offset-2 hover:underline"
                                    >
                                        {bom.code} v{bom.version}
                                    </Link>{' '}
                                    · output {bom.output_qty} {bom.uom} per
                                    batch
                                </p>
                                {item && can('manufacturing.orders.manage') && (
                                    <Button asChild size="sm" variant="outline">
                                        <Link
                                            href={
                                                createOrder({
                                                    query: { item: item.id },
                                                }).url
                                            }
                                        >
                                            New production order
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">
                                No active bill of materials.
                                {item && can('manufacturing.bom.manage') && (
                                    <>
                                        {' '}
                                        <Link
                                            href={
                                                createBom({
                                                    query: { item: item.id },
                                                }).url
                                            }
                                            className="underline-offset-2 hover:underline"
                                        >
                                            Create a BOM
                                        </Link>
                                    </>
                                )}
                            </p>
                        )}
                    </section>
                )}
            </form>

            {item && stockCard && (
                <section
                    aria-labelledby="stock-card"
                    className="grid max-w-5xl gap-2"
                >
                    <h2 id="stock-card" className="text-[15px] font-semibold">
                        Stock card
                    </h2>
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Date</TableHead>
                                    <TableHead scope="col">Document</TableHead>
                                    {lotsOn && (
                                        <TableHead scope="col">Lot</TableHead>
                                    )}
                                    <TableHead scope="col">Location</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        In
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Out
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Balance
                                    </TableHead>
                                    {costsVisible && (
                                        <TableHead
                                            scope="col"
                                            className={numCell}
                                        >
                                            Unit cost
                                        </TableHead>
                                    )}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow className="text-muted-foreground">
                                    <TableCell>
                                        {stockCard.opening.date}
                                    </TableCell>
                                    <TableCell colSpan={lotsOn ? 4 : 3}>
                                        Opening balance
                                    </TableCell>
                                    <TableCell />
                                    <TableCell className={numCell}>
                                        {qty(stockCard.opening.balance)}
                                    </TableCell>
                                    {costsVisible && (
                                        <TableCell className={numCell}>
                                            {money(stockCard.opening.unit_cost)}
                                        </TableCell>
                                    )}
                                </TableRow>
                                {stockCard.rows.map((row, position) => (
                                    <TableRow
                                        key={position}
                                        className={
                                            row.is_reversal
                                                ? 'bg-destructive/5'
                                                : undefined
                                        }
                                    >
                                        <TableCell>{row.date}</TableCell>
                                        <TableCell>
                                            <Link
                                                href={
                                                    showDocument(
                                                        row.document_id,
                                                    ).url
                                                }
                                                className="font-mono text-xs hover:underline"
                                            >
                                                {row.document_number}
                                            </Link>
                                            {row.is_reversal && (
                                                <StatusBadge
                                                    tone="danger"
                                                    className="ml-2"
                                                >
                                                    Reversal
                                                </StatusBadge>
                                            )}
                                        </TableCell>
                                        {lotsOn && (
                                            <TableCell className="font-mono text-xs">
                                                {row.lot ?? '—'}
                                            </TableCell>
                                        )}
                                        <TableCell>{row.location}</TableCell>
                                        <TableCell className={numCell}>
                                            {qty(row.in)}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {qty(row.out)}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {qty(row.balance)}
                                        </TableCell>
                                        {costsVisible && (
                                            <TableCell className={numCell}>
                                                {money(row.unit_cost)}
                                            </TableCell>
                                        )}
                                    </TableRow>
                                ))}
                                {stockCard.rows.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={lotsOn ? 8 : 7}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No movements yet.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        Latest 50 movements.
                    </p>
                </section>
            )}
        </AppLayout>
    );
}
