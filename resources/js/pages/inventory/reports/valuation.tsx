import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import {
    cleanQuery,
    FieldError,
    Kpi,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { money } from '@/lib/inventory-format';
import { valuation, writeDown } from '@/routes/inventory/reports';

type NrvRow = {
    item_id: number;
    sku: string;
    item: string;
    qty: string;
    qty_raw: string | null;
    unit_cost: string;
    unit_cost_raw: string | null;
    nrv: string | null;
    write_down: string;
};

const ALL = 'all';

export default function StockValuation({
    filters,
    warehouses,
    kpis,
    groups,
    nrvRows,
    canPostWriteDown,
}: {
    filters: { as_of: string; warehouse: number | null; group: string };
    warehouses: { id: number; code: string; name: string }[];
    kpis: {
        inventory_value: string | null;
        item_count: number;
        gl_balance: string | null;
        gl_accounts: string;
        gl_matches: boolean | null;
        pending_entries: number;
        write_down_needed: string | null;
        allowance: string | null;
        slow_value: string | null;
        slow_count: number;
        wip_value: string | null;
        wip_orders: number;
    };
    groups: {
        label: string;
        costing: string;
        items: number;
        value: string | null;
        share: string;
    }[];
    nrvRows: NrvRow[];
    canPostWriteDown: boolean;
}) {
    const { errors } = usePage().props as { errors: Record<string, string> };
    const [nrv, setNrv] = useState<Record<number, string>>(() =>
        Object.fromEntries(nrvRows.map((row) => [row.item_id, row.nrv ?? ''])),
    );

    function go(patch: Partial<typeof filters>) {
        const next = { ...filters, ...patch };
        router.get(
            valuation({
                query: cleanQuery({
                    as_of: next.as_of,
                    warehouse: next.warehouse,
                    group: next.group === 'category' ? '' : next.group,
                }),
            }).url,
        );
    }

    function preview(row: NrvRow) {
        const value = Number(nrv[row.item_id]);
        const cost = Number(row.unit_cost_raw);
        const qtyValue = Number(row.qty_raw);

        if (nrv[row.item_id] === '' || Number.isNaN(value) || value >= cost) {
            return '0.00';
        }

        return ((cost - value) * qtyValue).toLocaleString('en-US', {
            minimumFractionDigits: 2,
            maximumFractionDigits: 2,
        });
    }

    return (
        <AppLayout
            title="Stock valuation"
            breadcrumbs={[{ label: 'Reports' }, { label: 'Stock valuation' }]}
        >
            <PageHeader
                title="Stock valuation"
                subtitle="Quantity × cost from the ledger, reconciled with the inventory GL accounts."
            />
            <div className="flex flex-wrap items-end gap-3">
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    As of
                    <Input
                        type="date"
                        className="h-9 w-44"
                        value={filters.as_of}
                        onChange={(event) =>
                            event.target.value &&
                            go({ as_of: event.target.value })
                        }
                    />
                </label>
                <div className="grid w-56 gap-1.5 text-xs text-muted-foreground">
                    Warehouse
                    <SelectBox
                        label="Warehouse"
                        value={
                            filters.warehouse ? String(filters.warehouse) : ALL
                        }
                        onChange={(value) =>
                            go({
                                warehouse: value === ALL ? null : Number(value),
                            })
                        }
                        options={[
                            { value: ALL, label: 'All warehouses' },
                            ...warehouses.map((warehouse) => ({
                                value: String(warehouse.id),
                                label: warehouse.code,
                            })),
                        ]}
                    />
                </div>
                <div className="grid w-44 gap-1.5 text-xs text-muted-foreground">
                    Group by
                    <SelectBox
                        label="Group by"
                        value={filters.group}
                        onChange={(value) => go({ group: value })}
                        options={[
                            { value: 'category', label: 'Category' },
                            { value: 'class', label: 'Item class' },
                        ]}
                    />
                </div>
            </div>
            <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                <Kpi
                    label="Inventory value"
                    value={money(kpis.inventory_value)}
                    note={
                        kpis.item_count +
                        ' items with stock' +
                        (kpis.wip_orders > 0
                            ? ' · WIP ' +
                              money(kpis.wip_value) +
                              ' in ' +
                              kpis.wip_orders +
                              ' orders'
                            : '')
                    }
                />
                <Kpi
                    label={'GL ' + (kpis.gl_accounts || 'inventory and WIP')}
                    value={money(kpis.gl_balance)}
                    tone={
                        kpis.gl_matches === null
                            ? undefined
                            : kpis.gl_matches
                              ? 'success'
                              : 'danger'
                    }
                    note={
                        kpis.gl_matches === null
                            ? 'Company-wide only'
                            : (kpis.gl_matches ? 'matches' : 'does not match') +
                              ' · ' +
                              kpis.pending_entries +
                              ' pending entries'
                    }
                />
                <Kpi
                    label="Write-down needed"
                    value={money(kpis.write_down_needed)}
                    note={
                        'lower of cost and NRV · allowance ' +
                        money(kpis.allowance)
                    }
                />
                <Kpi
                    label="Slow-moving > 180 d"
                    value={money(kpis.slow_value)}
                    note={kpis.slow_count + ' items'}
                />
            </div>
            <section className="grid gap-2">
                <h2 className="font-semibold">
                    By {filters.group === 'class' ? 'item class' : 'category'}
                </h2>
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Group</TableHead>
                                <TableHead scope="col">Costing</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Items
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Value
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Share
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {groups.map((group) => (
                                <TableRow key={group.label}>
                                    <TableCell>{group.label}</TableCell>
                                    <TableCell>{group.costing}</TableCell>
                                    <TableCell className={numCell}>
                                        {group.items}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {money(group.value)}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {group.share}
                                    </TableCell>
                                </TableRow>
                            ))}
                            <TableRow className="font-semibold">
                                <TableCell colSpan={2}>Total</TableCell>
                                <TableCell className={numCell}>
                                    {kpis.item_count}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {money(kpis.inventory_value)}
                                </TableCell>
                                <TableCell className={numCell}>100%</TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>
            </section>
            {nrvRows.length > 0 && (
                <section className="grid gap-2">
                    <div className="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 className="font-semibold">
                                Lower of cost and NRV
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                PAS 2: post the write-down at period end to 5195
                                / allowance 1149. Only the amount not yet in the
                                allowance is posted.
                            </p>
                        </div>
                        {canPostWriteDown && (
                            <Button
                                size="sm"
                                onClick={() =>
                                    router.post(
                                        writeDown(),
                                        {
                                            nrv: nrvRows.map((row) => ({
                                                item_id: row.item_id,
                                                nrv: nrv[row.item_id] || null,
                                            })),
                                        },
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Post write-down
                            </Button>
                        )}
                    </div>
                    <FieldError message={errors.nrv} />
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Item</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Qty
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Unit cost
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        NRV / unit
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Write-down
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {nrvRows.map((row) => (
                                    <TableRow key={row.item_id}>
                                        <TableCell>
                                            <span className="font-mono text-xs text-muted-foreground">
                                                {row.sku}
                                            </span>{' '}
                                            {row.item}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.qty}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.unit_cost}
                                        </TableCell>
                                        <TableCell className="w-36">
                                            <Input
                                                aria-label={
                                                    'NRV of ' + row.item
                                                }
                                                inputMode="decimal"
                                                className="h-8 text-right"
                                                disabled={!canPostWriteDown}
                                                value={nrv[row.item_id] ?? ''}
                                                onChange={(event) =>
                                                    setNrv((state) => ({
                                                        ...state,
                                                        [row.item_id]:
                                                            event.target.value,
                                                    }))
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {preview(row)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                </section>
            )}
        </AppLayout>
    );
}
