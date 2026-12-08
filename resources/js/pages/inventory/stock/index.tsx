import { router } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    numCell,
    PageHeader,
    PageNav,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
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
import { money, qty } from '@/lib/inventory-format';
import { index } from '@/routes/inventory/stock';
import type {
    Display,
    IdOption,
    Paginator,
    StockFilters,
    StockRow,
} from '@/types/inventory';

const stockStatusLabels: Record<string, string> = {
    available: 'Available',
    on_hold: 'On hold',
    partly_on_hold: 'Partly on hold',
    quarantine: 'Quarantine',
    blocked: 'Blocked',
    rejected: 'Rejected',
    expired: 'Expired',
    at_subcontractor: 'At subcontractor',
};

export default function StockIndex({
    filters,
    views,
    warehouses,
    rows,
    totalValue,
    showLotColumns,
}: {
    filters: StockFilters;
    views: { key: string; label: string }[];
    warehouses: IdOption[];
    rows: Paginator<StockRow>;
    totalValue: Display;
    showLotColumns: boolean;
}) {
    const link = (query: Partial<StockFilters>) =>
        index({ query: { ...filters, ...query } }).url;
    const go = (query: Partial<StockFilters>) =>
        router.get(link(query), {}, { preserveScroll: true });
    const view = filters.view ?? views[0]?.key ?? '';
    const costs = totalValue !== null;

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const input = new FormData(event.currentTarget).get('search');

        go({ search: typeof input === 'string' ? input.trim() : '', page: 1 });
    }

    return (
        <AppLayout
            title="Stock on hand"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Stock on hand' }]}
        >
            <PageHeader
                title="Stock on hand"
                subtitle={
                    costs
                        ? 'Total value ' + money(totalValue)
                        : 'Quantities by location.'
                }
            />

            <section aria-label="Stock list" className="grid gap-3">
                {views.length > 1 && (
                    <TabBar
                        label="Group by"
                        value={view}
                        tabs={views.map((entry) => ({
                            key: entry.key,
                            label: entry.label,
                        }))}
                        onChange={(key) => go({ view: key, page: 1 })}
                    />
                )}
                <div className="flex flex-wrap items-center gap-3">
                    <form
                        onSubmit={search}
                        role="search"
                        className="min-w-60 flex-1"
                    >
                        <Label htmlFor="stock-search" className="sr-only">
                            Search stock
                        </Label>
                        <Input
                            key={filters.search}
                            type="search"
                            id="stock-search"
                            name="search"
                            placeholder="Search by item, SKU or lot…"
                            defaultValue={filters.search ?? ''}
                            className="h-10 w-full"
                        />
                    </form>
                    {warehouses.length > 1 && (
                        <div className="w-56">
                            <SelectBox
                                label="Warehouse"
                                className="h-10"
                                value={
                                    filters.warehouse
                                        ? String(filters.warehouse)
                                        : 'all'
                                }
                                options={[
                                    { value: 'all', label: 'All warehouses' },
                                    ...warehouses.map((warehouse) => ({
                                        value: String(warehouse.id),
                                        label: warehouse.name,
                                    })),
                                ]}
                                onChange={(value) =>
                                    go({
                                        warehouse: value === 'all' ? '' : value,
                                        page: 1,
                                    })
                                }
                            />
                        </div>
                    )}
                </div>

                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Item</TableHead>
                                <TableHead scope="col">Location</TableHead>
                                {showLotColumns && (
                                    <>
                                        <TableHead scope="col">Lot</TableHead>
                                        <TableHead scope="col">
                                            Expiry
                                        </TableHead>
                                        <TableHead scope="col">
                                            Status
                                        </TableHead>
                                    </>
                                )}
                                <TableHead scope="col" className={numCell}>
                                    On hand
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Reserved
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Available
                                </TableHead>
                                {costs && (
                                    <TableHead scope="col" className={numCell}>
                                        Value
                                    </TableHead>
                                )}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {rows.data.map((row, position) => (
                                <TableRow key={position}>
                                    <TableCell>
                                        <span className="font-medium">
                                            {row.item}
                                        </span>
                                        <span className="ml-2 font-mono text-xs text-muted-foreground">
                                            {row.sku}
                                        </span>
                                    </TableCell>
                                    <TableCell>{row.location}</TableCell>
                                    {showLotColumns && (
                                        <>
                                            <TableCell className="font-mono text-xs">
                                                {row.lot ?? '—'}
                                            </TableCell>
                                            <TableCell>
                                                {row.expiry ?? '—'}
                                            </TableCell>
                                            <TableCell>
                                                {row.status
                                                    ? (stockStatusLabels[
                                                          row.status
                                                      ] ?? row.status)
                                                    : '—'}
                                            </TableCell>
                                        </>
                                    )}
                                    <TableCell className={numCell}>
                                        {qty(row.on_hand)} {row.uom}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {qty(row.reserved)} {row.uom}
                                    </TableCell>
                                    <TableCell
                                        className={numCell + ' font-semibold'}
                                    >
                                        {qty(row.available)} {row.uom}
                                    </TableCell>
                                    {costs && (
                                        <TableCell className={numCell}>
                                            {money(row.value)}
                                        </TableCell>
                                    )}
                                </TableRow>
                            ))}
                            {rows.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={12}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No stock matches these filters.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
                <PageNav
                    data={rows}
                    noun="rows"
                    href={(page) => link({ page })}
                />
            </section>
        </AppLayout>
    );
}
