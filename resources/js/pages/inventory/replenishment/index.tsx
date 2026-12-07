import { router } from '@inertiajs/react';
import { useState } from 'react';
import {
    cleanQuery,
    numCell,
    PageHeader,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import {
    index,
    productionOrders,
    purchaseRequest,
} from '@/routes/inventory/replenishment';

type Source = 'all' | 'buy' | 'make';

type Row = {
    rule_id: number;
    item_id: number;
    sku: string;
    item: string;
    uom: string;
    on_hand: string;
    incoming: string;
    reserved: string;
    projected: string;
    min: string;
    max: string;
    suggested: string;
    source: 'buy' | 'make';
};

export default function ReplenishmentIndex({
    filters,
    warehouses,
    sourceCounts,
    rows,
    can,
}: {
    filters: { warehouse: number | null; source: Source };
    warehouses: { id: number; code: string; name: string }[];
    sourceCounts: Record<Source, number>;
    rows: Row[];
    can: { purchase: boolean; produce: boolean };
}) {
    const [selected, setSelected] = useState<number[]>([]);
    const chosen = rows.filter((row) => selected.includes(row.rule_id));
    const buy = chosen.filter((row) => row.source === 'buy');
    const make = chosen.filter((row) => row.source === 'make');

    function go(query: { warehouse?: number | null; source?: Source }) {
        router.get(
            index({
                query: cleanQuery({
                    warehouse: query.warehouse ?? filters.warehouse,
                    source:
                        (query.source ?? filters.source) === 'all'
                            ? ''
                            : (query.source ?? filters.source),
                }),
            }).url,
        );
    }

    function toggle(ruleId: number) {
        setSelected((state) =>
            state.includes(ruleId)
                ? state.filter((id) => id !== ruleId)
                : [...state, ruleId],
        );
    }

    return (
        <AppLayout
            title="Replenishment"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Replenishment' }]}
        >
            <PageHeader
                title="Replenishment"
                subtitle="Items whose projected stock is below the reorder minimum."
            />
            <div className="flex flex-wrap items-end justify-between gap-3">
                <div className="grid w-64 gap-1.5">
                    <span className="text-xs text-muted-foreground">
                        Warehouse
                    </span>
                    <SelectBox
                        label="Warehouse"
                        value={
                            filters.warehouse ? String(filters.warehouse) : ''
                        }
                        onChange={(value) => go({ warehouse: Number(value) })}
                        options={warehouses.map((warehouse) => ({
                            value: String(warehouse.id),
                            label: warehouse.code + ' · ' + warehouse.name,
                        }))}
                    />
                </div>
                <TabBar<Source>
                    label="Source"
                    value={filters.source}
                    tabs={[
                        { key: 'all', label: 'All', count: sourceCounts.all },
                        { key: 'buy', label: 'Buy', count: sourceCounts.buy },
                        {
                            key: 'make',
                            label: 'Make',
                            count: sourceCounts.make,
                        },
                    ]}
                    onChange={(source) => go({ source })}
                />
            </div>
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col" className="w-8">
                                <span className="sr-only">Select</span>
                            </TableHead>
                            <TableHead scope="col">Item</TableHead>
                            <TableHead scope="col" className={numCell}>
                                On hand
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Incoming
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Reserved
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Projected
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Min
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Max
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Suggested
                            </TableHead>
                            <TableHead scope="col">Source</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow key={row.rule_id}>
                                <TableCell>
                                    <input
                                        type="checkbox"
                                        aria-label={'Select ' + row.item}
                                        checked={selected.includes(row.rule_id)}
                                        onChange={() => toggle(row.rule_id)}
                                    />
                                </TableCell>
                                <TableCell>
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {row.sku}
                                    </span>{' '}
                                    {row.item}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.on_hand} {row.uom}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.incoming}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.reserved}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.projected}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.min}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.max}
                                </TableCell>
                                <TableCell
                                    className={numCell + ' font-semibold'}
                                >
                                    {row.suggested} {row.uom}
                                </TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={
                                            row.source === 'buy'
                                                ? 'info'
                                                : 'warning'
                                        }
                                    >
                                        {row.source === 'buy' ? 'Buy' : 'Make'}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {rows.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={10}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    Nothing below the reorder minimum.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <div className="flex flex-wrap items-center justify-between gap-3">
                <p className="text-xs text-muted-foreground">
                    Suggested = max − projected, rounded up to the rule's
                    multiple. Projected = on hand + incoming − reserved.
                </p>
                <div className="flex items-center gap-2">
                    <span className="text-sm text-muted-foreground">
                        {chosen.length} selected · {buy.length} to buy,{' '}
                        {make.length} to make
                    </span>
                    {can.purchase && (
                        <Button
                            size="sm"
                            disabled={buy.length === 0}
                            onClick={() =>
                                router.post(purchaseRequest(), {
                                    rule_ids: buy.map((row) => row.rule_id),
                                })
                            }
                        >
                            Create purchase request ({buy.length})
                        </Button>
                    )}
                    {can.produce && (
                        <Button
                            size="sm"
                            variant={can.purchase ? 'outline' : 'default'}
                            disabled={make.length === 0}
                            onClick={() =>
                                router.post(
                                    productionOrders(),
                                    {
                                        rule_ids: make.map(
                                            (row) => row.rule_id,
                                        ),
                                        warehouse: filters.warehouse,
                                    },
                                    { onSuccess: () => setSelected([]) },
                                )
                            }
                        >
                            Create production orders ({make.length})
                        </Button>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
