import { Link, router, useForm } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    fieldStyle,
    numCell,
    PageHeader,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import type { StatusTone } from '@/components/status-badge';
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
import { cn } from '@/lib/utils';
import { show as showOrder } from '@/routes/manufacturing/orders';
import { firm, run as runPlanning } from '@/routes/manufacturing/planning';
import { update as updateForecast } from '@/routes/manufacturing/planning/forecasts';
import { update as updateItem } from '@/routes/manufacturing/planning/items';

type Option = { value: string; label: string };

type Week = { start: string; label: string };

type GridRowKey =
    | 'gross'
    | 'scheduled_receipts'
    | 'projected_on_hand'
    | 'net'
    | 'planned_receipt'
    | 'planned_release';

type PlanningParams = {
    lead_time_days: string;
    safety_stock: string;
    lot_sizing: string;
    lot_size: string;
    moq: string;
    order_multiple: string;
};

type Grid = {
    item_id: number;
    sku: string;
    name: string;
    uom: string;
    level: number;
    make: boolean;
    summary: string;
    params: PlanningParams;
    rows: Record<GridRowKey, string[]>;
};

type DocumentLink = { label: string; order_id: number | null };

type PlannedOrder = {
    id: number;
    type: 'make' | 'buy';
    type_label: string;
    item_id: number;
    sku: string;
    item: string;
    qty: string;
    level: number;
    release: string | null;
    release_date: string | null;
    due: string;
    due_date: string;
    exception: 'release_now' | 'late' | 'cancel' | 'reschedule' | null;
    exception_label: string | null;
    supply: DocumentLink | null;
    firmed: (DocumentLink & { type: string | null }) | null;
    firmable: boolean;
};

type Run = {
    id: number;
    horizon_weeks: number;
    demand_source: string;
    warehouse: string;
    run_at: string;
    run_by: string;
    stats: { items: number; planned: number; exceptions: number };
};

type Forecast = {
    weeks: Week[];
    items: { id: number; label: string; qty: Record<string, string> }[];
    options: Option[];
};

type Can = { run: boolean; firmBuy: boolean; firmBuyNote: string | null };

const gridRows: { key: GridRowKey; label: string }[] = [
    { key: 'gross', label: 'Gross requirement' },
    { key: 'scheduled_receipts', label: 'Scheduled receipts' },
    { key: 'projected_on_hand', label: 'Projected on hand' },
    { key: 'net', label: 'Net requirement' },
    { key: 'planned_receipt', label: 'Planned receipt' },
    { key: 'planned_release', label: 'Planned release' },
];

const exceptionTones: Record<
    NonNullable<PlannedOrder['exception']>,
    StatusTone
> = {
    release_now: 'warning',
    late: 'danger',
    cancel: 'muted',
    reschedule: 'info',
};

const demandOptions: Option[] = [
    { value: 'forecast_and_orders', label: 'Forecast + open orders' },
    { value: 'orders_only', label: 'Open orders only' },
];

export default function MaterialPlanningIndex({
    warehouses,
    defaults,
    run,
    weeks,
    grids,
    plannedOrders,
    forecast,
    lotSizings,
    can,
}: {
    warehouses: { id: number; label: string }[];
    defaults: {
        horizon_weeks: number;
        demand_source: string;
        warehouse_id: number | null;
    };
    run: Run | null;
    weeks: Week[];
    grids: Grid[];
    plannedOrders: PlannedOrder[];
    forecast: Forecast;
    lotSizings: Option[];
    can: Can;
}) {
    const form = useForm({
        horizon_weeks: String(defaults.horizon_weeks),
        demand_source: defaults.demand_source,
        warehouse_id: defaults.warehouse_id
            ? String(defaults.warehouse_id)
            : '',
    });

    function submitRun() {
        form.transform((data) => ({
            ...data,
            horizon_weeks: Number(data.horizon_weeks),
            warehouse_id: Number(data.warehouse_id),
        }));
        form.submit(runPlanning(), { preserveScroll: true });
    }

    const exceptions = plannedOrders.filter((row) => row.exception !== null);

    return (
        <AppLayout
            title="Material planning"
            breadcrumbs={[
                { label: 'Manufacturing' },
                { label: 'Material planning' },
            ]}
        >
            <PageHeader
                title="Material planning"
                subtitle="Gross to net by week: demand, stock and open orders explode through BOMs into planned orders."
                actions={
                    can.run && (
                        <Button
                            size="sm"
                            onClick={submitRun}
                            disabled={
                                form.processing || !form.data.warehouse_id
                            }
                        >
                            {form.processing ? 'Running…' : 'Run planning'}
                        </Button>
                    )
                }
            />
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid w-40 gap-1.5">
                    <Label
                        htmlFor="mrp-horizon"
                        className="text-xs text-muted-foreground"
                    >
                        Horizon
                    </Label>
                    <SelectBox
                        id="mrp-horizon"
                        value={form.data.horizon_weeks}
                        onChange={(value) =>
                            form.setData('horizon_weeks', value)
                        }
                        disabled={!can.run}
                        invalid={Boolean(form.errors.horizon_weeks)}
                        options={['4', '8', '13'].map((value) => ({
                            value,
                            label: value + ' weeks',
                        }))}
                    />
                </div>
                <div className="grid w-56 gap-1.5">
                    <Label
                        htmlFor="mrp-demand"
                        className="text-xs text-muted-foreground"
                    >
                        Demand
                    </Label>
                    <SelectBox
                        id="mrp-demand"
                        value={form.data.demand_source}
                        onChange={(value) =>
                            form.setData('demand_source', value)
                        }
                        disabled={!can.run}
                        invalid={Boolean(form.errors.demand_source)}
                        options={demandOptions}
                    />
                </div>
                <div className="grid w-64 gap-1.5">
                    <Label
                        htmlFor="mrp-warehouse"
                        className="text-xs text-muted-foreground"
                    >
                        Warehouse
                    </Label>
                    <SelectBox
                        id="mrp-warehouse"
                        value={form.data.warehouse_id}
                        onChange={(value) =>
                            form.setData('warehouse_id', value)
                        }
                        disabled={!can.run}
                        invalid={Boolean(form.errors.warehouse_id)}
                        placeholder="Select a warehouse"
                        options={warehouses.map((warehouse) => ({
                            value: String(warehouse.id),
                            label: warehouse.label,
                        }))}
                    />
                </div>
                <p className="pb-2 text-sm text-muted-foreground">
                    {run
                        ? `Last run ${run.run_at} by ${run.run_by} · ${run.warehouse} · ${run.horizon_weeks} weeks · ${run.stats.items} items · ${run.stats.exceptions} exceptions`
                        : 'Planning has not been run yet.'}
                </p>
            </div>
            <FieldError
                message={
                    form.errors.horizon_weeks ??
                    form.errors.demand_source ??
                    form.errors.warehouse_id
                }
            />
            {exceptions.length > 0 && <Exceptions rows={exceptions} />}
            {run && (
                <Grids
                    grids={grids}
                    weeks={weeks}
                    lotSizings={lotSizings}
                    canEdit={can.run}
                />
            )}
            {run && <PlannedOrders rows={plannedOrders} can={can} />}
            <ForecastEditor forecast={forecast} canEdit={can.run} />
        </AppLayout>
    );
}

function DocumentRef({ link }: { link: DocumentLink }) {
    return link.order_id ? (
        <Link href={showOrder(link.order_id).url} className="hover:underline">
            {link.label}
        </Link>
    ) : (
        <span>{link.label}</span>
    );
}

function Exceptions({ rows }: { rows: PlannedOrder[] }) {
    return (
        <section
            aria-labelledby="mrp-exceptions"
            className="grid gap-3 rounded-md border border-border p-4"
        >
            <h2 id="mrp-exceptions" className="text-base font-semibold">
                Exceptions{' '}
                <span className="text-sm font-normal text-muted-foreground">
                    {rows.length}
                </span>
            </h2>
            <ul className="grid gap-2 text-sm">
                {rows.map((row) => (
                    <li
                        key={row.id}
                        className="flex flex-wrap items-center gap-2"
                    >
                        {row.exception && (
                            <StatusBadge tone={exceptionTones[row.exception]}>
                                {row.exception_label}
                            </StatusBadge>
                        )}
                        <span className="font-mono text-xs text-muted-foreground">
                            {row.sku}
                        </span>
                        <span>{row.item}</span>
                        <span className="text-muted-foreground">
                            · {row.qty}
                            {row.supply
                                ? ' · existing '
                                : ' · planned ' +
                                  row.type_label.toLowerCase() +
                                  ', due ' +
                                  row.due}
                        </span>
                        {row.supply && <DocumentRef link={row.supply} />}
                        {row.supply && (
                            <span className="text-muted-foreground">
                                (due {row.due_date})
                            </span>
                        )}
                    </li>
                ))}
            </ul>
        </section>
    );
}

function Grids({
    grids,
    weeks,
    lotSizings,
    canEdit,
}: {
    grids: Grid[];
    weeks: Week[];
    lotSizings: Option[];
    canEdit: boolean;
}) {
    const levels = useMemo(
        () =>
            Array.from(new Set(grids.map((grid) => grid.level))).sort(
                (a, b) => a - b,
            ),
        [grids],
    );
    const [level, setLevel] = useState<string>('all');
    const shown = grids.filter(
        (grid) => level === 'all' || String(grid.level) === level,
    );

    if (grids.length === 0) {
        return (
            <p className="rounded-md border border-border p-6 text-center text-sm text-muted-foreground">
                No demand or open supply within the horizon. Add a forecast or
                open production orders, then run planning again.
            </p>
        );
    }

    return (
        <section aria-label="Bucket grids" className="grid gap-4">
            <TabBar<string>
                label="Level"
                value={level}
                tabs={[
                    { key: 'all', label: 'All levels', count: grids.length },
                    ...levels.map((value) => ({
                        key: String(value),
                        label: 'Level ' + value,
                        count: grids.filter((grid) => grid.level === value)
                            .length,
                    })),
                ]}
                onChange={setLevel}
            />
            <div className="grid gap-4 xl:grid-cols-2">
                {shown.map((grid) => (
                    <GridCard
                        key={grid.item_id}
                        grid={grid}
                        weeks={weeks}
                        lotSizings={lotSizings}
                        canEdit={canEdit}
                    />
                ))}
            </div>
        </section>
    );
}

function GridCard({
    grid,
    weeks,
    lotSizings,
    canEdit,
}: {
    grid: Grid;
    weeks: Week[];
    lotSizings: Option[];
    canEdit: boolean;
}) {
    const [editing, setEditing] = useState(false);

    return (
        <section
            aria-labelledby={'grid-' + grid.item_id}
            className="grid min-w-0 content-start gap-3 rounded-md border border-border p-4"
        >
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="grid gap-0.5">
                    <h2
                        id={'grid-' + grid.item_id}
                        className="text-base font-semibold"
                    >
                        <span className="font-mono text-sm">{grid.sku}</span>{' '}
                        {grid.name} · level {grid.level}
                    </h2>
                    <p className="text-sm text-muted-foreground">
                        {grid.summary}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <StatusBadge tone={grid.make ? 'info' : 'draft'}>
                        {grid.make ? 'Make' : 'Buy'}
                    </StatusBadge>
                    {canEdit && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            aria-expanded={editing}
                            onClick={() => setEditing((state) => !state)}
                        >
                            {editing ? 'Close' : 'Parameters'}
                        </Button>
                    )}
                </div>
            </div>
            {editing && (
                <ParamsForm
                    grid={grid}
                    lotSizings={lotSizings}
                    onSaved={() => setEditing(false)}
                />
            )}
            <div className="overflow-x-auto rounded-md border border-border">
                <Table className="text-sm">
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Week</TableHead>
                            {weeks.map((week) => (
                                <TableHead
                                    key={week.start}
                                    scope="col"
                                    className={numCell}
                                    title={'Week of ' + week.start}
                                >
                                    {week.label}
                                </TableHead>
                            ))}
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {gridRows.map((row) => {
                            const strong = row.key === 'planned_release';

                            return (
                                <TableRow key={row.key}>
                                    <TableHead
                                        scope="row"
                                        className={cn(
                                            'font-normal whitespace-nowrap',
                                            strong
                                                ? 'font-semibold text-foreground'
                                                : 'text-muted-foreground',
                                        )}
                                    >
                                        {row.label}
                                    </TableHead>
                                    {grid.rows[row.key].map((value, index) => (
                                        <TableCell
                                            key={weeks[index]?.start ?? index}
                                            className={cn(
                                                numCell,
                                                strong && 'font-semibold',
                                            )}
                                        >
                                            {value}
                                        </TableCell>
                                    ))}
                                </TableRow>
                            );
                        })}
                    </TableBody>
                </Table>
            </div>
        </section>
    );
}

function ParamsForm({
    grid,
    lotSizings,
    onSaved,
}: {
    grid: Grid;
    lotSizings: Option[];
    onSaved: () => void;
}) {
    const form = useForm<PlanningParams>({ ...grid.params });
    const { data, setData, errors } = form;

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.submit(updateItem(grid.item_id), {
            preserveScroll: true,
            onSuccess: onSaved,
        });
    }

    const field = (
        key: Exclude<keyof PlanningParams, 'lot_sizing'>,
        label: string,
    ) => (
        <div className="grid gap-1.5">
            <Label htmlFor={`params-${grid.item_id}-${key}`}>{label}</Label>
            <Input
                id={`params-${grid.item_id}-${key}`}
                value={data[key]}
                inputMode={key === 'lead_time_days' ? 'numeric' : 'decimal'}
                aria-invalid={Boolean(errors[key])}
                onChange={(event) => setData(key, event.target.value)}
                className={fieldStyle}
            />
            <FieldError message={errors[key]} />
        </div>
    );

    return (
        <form
            onSubmit={submit}
            noValidate
            className="grid gap-3 rounded-md bg-muted/40 p-3"
        >
            <div className="grid gap-3 sm:grid-cols-3">
                {field('lead_time_days', 'Lead time (days)')}
                {field('safety_stock', 'Safety stock (' + grid.uom + ')')}
                <div className="grid gap-1.5">
                    <Label htmlFor={`params-${grid.item_id}-lot_sizing`}>
                        Lot sizing
                    </Label>
                    <SelectBox
                        id={`params-${grid.item_id}-lot_sizing`}
                        value={data.lot_sizing}
                        onChange={(value) => setData('lot_sizing', value)}
                        options={lotSizings}
                        invalid={Boolean(errors.lot_sizing)}
                    />
                    <FieldError message={errors.lot_sizing} />
                </div>
                {data.lot_sizing === 'fixed' && field('lot_size', 'Batch size')}
                {data.lot_sizing === 'moq_multiple' && field('moq', 'MOQ')}
                {data.lot_sizing === 'moq_multiple' &&
                    field('order_multiple', 'Order multiple')}
            </div>
            <div className="flex justify-end">
                <Button type="submit" size="sm" disabled={form.processing}>
                    Save parameters
                </Button>
            </div>
        </form>
    );
}

type Filter = 'all' | 'make' | 'buy';

function PlannedOrders({ rows, can }: { rows: PlannedOrder[]; can: Can }) {
    const [filter, setFilter] = useState<Filter>('all');
    const [selected, setSelected] = useState<number[]>([]);
    const [processing, setProcessing] = useState(false);
    const shown = rows.filter((row) => filter === 'all' || row.type === filter);
    const chosen = rows.filter(
        (row) => selected.includes(row.id) && row.firmable,
    );
    const make = chosen.filter((row) => row.type === 'make');
    const buy = chosen.filter((row) => row.type === 'buy');
    const count = (type: Filter) =>
        rows.filter((row) => type === 'all' || row.type === type).length;

    function toggle(id: number) {
        setSelected((state) =>
            state.includes(id)
                ? state.filter((value) => value !== id)
                : [...state, id],
        );
    }

    function submit(type: 'make' | 'buy', ids: number[]) {
        router.post(
            firm().url,
            { type, ids },
            {
                preserveScroll: true,
                onStart: () => setProcessing(true),
                onFinish: () => setProcessing(false),
                onSuccess: () => setSelected([]),
            },
        );
    }

    return (
        <section
            aria-labelledby="mrp-planned"
            className="grid gap-3 rounded-md border border-border p-4"
        >
            <h2 id="mrp-planned" className="text-base font-semibold">
                Planned orders
            </h2>
            <TabBar<Filter>
                label="Order type"
                value={filter}
                tabs={[
                    { key: 'all', label: 'All', count: count('all') },
                    { key: 'make', label: 'Make', count: count('make') },
                    { key: 'buy', label: 'Buy', count: count('buy') },
                ]}
                onChange={setFilter}
            />
            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col" className="w-8">
                                <span className="sr-only">Select</span>
                            </TableHead>
                            <TableHead scope="col">Type</TableHead>
                            <TableHead scope="col">Item</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Qty
                            </TableHead>
                            <TableHead scope="col">Release</TableHead>
                            <TableHead scope="col">Due</TableHead>
                            <TableHead scope="col">Exception</TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {shown.map((row) => (
                            <TableRow key={row.id}>
                                <TableCell>
                                    {row.firmable && can.run && (
                                        <input
                                            type="checkbox"
                                            aria-label={
                                                'Select ' +
                                                row.sku +
                                                ' ' +
                                                row.item +
                                                ' due ' +
                                                row.due
                                            }
                                            checked={selected.includes(row.id)}
                                            onChange={() => toggle(row.id)}
                                        />
                                    )}
                                </TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={
                                            row.type === 'make'
                                                ? 'info'
                                                : 'draft'
                                        }
                                    >
                                        {row.type_label}
                                    </StatusBadge>
                                </TableCell>
                                <TableCell>
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {row.sku}
                                    </span>{' '}
                                    {row.item}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.qty}
                                </TableCell>
                                <TableCell
                                    title={row.release_date ?? undefined}
                                >
                                    {row.release ?? '—'}
                                </TableCell>
                                <TableCell title={row.due_date}>
                                    {row.due}
                                </TableCell>
                                <TableCell>
                                    {row.exception && (
                                        <StatusBadge
                                            tone={exceptionTones[row.exception]}
                                        >
                                            {row.exception_label}
                                        </StatusBadge>
                                    )}
                                </TableCell>
                                <TableCell className="text-sm">
                                    {row.firmed ? (
                                        <span className="flex flex-wrap items-center gap-1">
                                            <StatusBadge tone="success">
                                                Firmed
                                            </StatusBadge>
                                            <DocumentRef link={row.firmed} />
                                        </span>
                                    ) : row.supply ? (
                                        <span className="text-muted-foreground">
                                            Existing:{' '}
                                            <DocumentRef link={row.supply} />
                                        </span>
                                    ) : (
                                        <span className="text-muted-foreground">
                                            Planned
                                        </span>
                                    )}
                                </TableCell>
                            </TableRow>
                        ))}
                        {shown.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={8}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No planned orders.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-sm text-muted-foreground">
                    Firming turns Buy into purchase request lines and Make into
                    draft production orders.
                    {can.firmBuyNote && (
                        <span className="block">{can.firmBuyNote}</span>
                    )}
                </p>
                {can.run && (
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            size="sm"
                            variant="outline"
                            disabled={
                                !can.firmBuy || buy.length === 0 || processing
                            }
                            onClick={() =>
                                submit(
                                    'buy',
                                    buy.map((row) => row.id),
                                )
                            }
                        >
                            Firm as purchase request ({buy.length})
                        </Button>
                        <Button
                            size="sm"
                            disabled={make.length === 0 || processing}
                            onClick={() =>
                                submit(
                                    'make',
                                    make.map((row) => row.id),
                                )
                            }
                        >
                            Firm as production orders ({make.length})
                        </Button>
                    </div>
                )}
            </div>
        </section>
    );
}

function ForecastEditor({
    forecast,
    canEdit,
}: {
    forecast: Forecast;
    canEdit: boolean;
}) {
    const [itemId, setItemId] = useState<string>(
        forecast.items[0] ? String(forecast.items[0].id) : '',
    );
    const quantities = (id: string) =>
        Object.fromEntries(
            forecast.weeks.map((week) => [
                week.start,
                forecast.items.find((item) => String(item.id) === id)?.qty[
                    week.start
                ] ?? '',
            ]),
        );
    const form = useForm<{ item_id: string; weeks: Record<string, string> }>({
        item_id: itemId,
        weeks: quantities(itemId),
    });

    function choose(id: string) {
        setItemId(id);
        form.setData({ item_id: id, weeks: quantities(id) });
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.transform((data) => ({
            item_id: Number(data.item_id),
            weeks: Object.entries(data.weeks).map(([week_start, qty]) => ({
                week_start,
                qty,
            })),
        }));
        form.submit(updateForecast(), { preserveScroll: true });
    }

    const errors = form.errors as Record<string, string | undefined>;
    const firstError = Object.entries(errors).find(([key]) =>
        key.startsWith('weeks'),
    )?.[1];

    return (
        <section
            aria-labelledby="mrp-forecast"
            className="grid gap-3 rounded-md border border-border p-4"
        >
            <div className="grid gap-0.5">
                <h2 id="mrp-forecast" className="text-base font-semibold">
                    Demand forecast
                </h2>
                <p className="text-sm text-muted-foreground">
                    Weekly forecast in the item's base unit. Used when demand is
                    “Forecast + open orders”.
                </p>
            </div>
            {forecast.items.length > 0 && (
                <ul
                    className="flex flex-wrap gap-2 text-sm"
                    aria-label="Items with a forecast"
                >
                    {forecast.items.map((item) => (
                        <li key={item.id}>
                            <button
                                type="button"
                                className={cn(
                                    'rounded-full border px-3 py-1',
                                    String(item.id) === itemId
                                        ? 'border-primary font-semibold'
                                        : 'border-border text-muted-foreground',
                                )}
                                onClick={() => choose(String(item.id))}
                            >
                                {item.label}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
            <form onSubmit={submit} noValidate className="grid gap-3">
                <div className="grid max-w-md gap-1.5">
                    <Label htmlFor="forecast-item">Item</Label>
                    <SelectBox
                        id="forecast-item"
                        value={form.data.item_id}
                        onChange={choose}
                        options={forecast.options}
                        placeholder="Select an item"
                        disabled={!canEdit && forecast.items.length === 0}
                        invalid={Boolean(errors.item_id)}
                    />
                    <FieldError message={errors.item_id} />
                </div>
                {form.data.item_id && (
                    <div className="grid grid-cols-[repeat(auto-fill,minmax(6.5rem,1fr))] gap-2">
                        {forecast.weeks.map((week) => (
                            <div key={week.start} className="grid gap-1">
                                <Label
                                    htmlFor={'forecast-' + week.start}
                                    className="text-xs text-muted-foreground"
                                    title={'Week of ' + week.start}
                                >
                                    {week.label}
                                </Label>
                                <Input
                                    id={'forecast-' + week.start}
                                    inputMode="decimal"
                                    value={form.data.weeks[week.start] ?? ''}
                                    readOnly={!canEdit}
                                    onChange={(event) =>
                                        form.setData('weeks', {
                                            ...form.data.weeks,
                                            [week.start]: event.target.value,
                                        })
                                    }
                                    className={cn(
                                        fieldStyle,
                                        'text-right tabular-nums',
                                    )}
                                />
                            </div>
                        ))}
                    </div>
                )}
                <FieldError message={firstError} />
                {canEdit && (
                    <div className="flex justify-end">
                        <Button
                            type="submit"
                            size="sm"
                            disabled={form.processing || !form.data.item_id}
                        >
                            Save forecast
                        </Button>
                    </div>
                )}
            </form>
        </section>
    );
}
