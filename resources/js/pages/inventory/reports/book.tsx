import { router } from '@inertiajs/react';
import {
    cleanQuery,
    numCell,
    PageHeader,
    PageNav,
    SelectBox,
    TaxpayerHeader,
} from '@/components/inventory/shared';
import type { TaxpayerHeaderData } from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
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
import { book, bookExport } from '@/routes/inventory/reports';
import type { Option, Paginator } from '@/types/inventory';

type BookLine = {
    date: string;
    reference: string;
    item_code: string;
    item_name: string;
    description: string;
    unit: string;
    qty_in: string | null;
    qty_out: string | null;
    unit_price: string | null;
    amount: string | null;
    is_reversal: boolean;
};

type Filters = {
    from: string;
    to: string;
    item: number | null;
    warehouse: number | null;
    page: number;
};

const ALL = 'all';

export default function InventoryBook({
    filters,
    warehouses,
    items,
    header,
    lines,
}: {
    filters: Filters;
    warehouses: { id: number; code: string; name: string }[];
    items: Option[];
    header: TaxpayerHeaderData;
    lines: Paginator<BookLine>;
}) {
    const query = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };

        return cleanQuery({
            from: next.from,
            to: next.to,
            item: next.item,
            warehouse: next.warehouse,
            page: next.page > 1 ? next.page : null,
        });
    };
    const go = (patch: Partial<Filters>) =>
        router.get(book({ query: query({ ...patch, page: 1 }) }).url);

    return (
        <AppLayout
            title="Inventory book"
            breadcrumbs={[{ label: 'Reports' }, { label: 'Inventory book' }]}
        >
            <PageHeader
                title="Inventory book"
                subtitle="Computerised inventory book for BIR, built from the stock ledger."
                actions={
                    <>
                        <Button asChild size="sm" variant="outline">
                            <a
                                href={
                                    bookExport({ query: query({ page: 1 }) })
                                        .url
                                }
                            >
                                Export CSV
                            </a>
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            onClick={() => window.print()}
                        >
                            Print
                        </Button>
                    </>
                }
            />
            <div className="flex flex-wrap items-end gap-3">
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    From
                    <Input
                        type="date"
                        className="h-9 w-40"
                        value={filters.from}
                        onChange={(event) =>
                            event.target.value &&
                            go({ from: event.target.value })
                        }
                    />
                </label>
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    To
                    <Input
                        type="date"
                        className="h-9 w-40"
                        value={filters.to}
                        onChange={(event) =>
                            event.target.value && go({ to: event.target.value })
                        }
                    />
                </label>
                <div className="grid w-64 gap-1.5 text-xs text-muted-foreground">
                    Item
                    <SelectBox
                        label="Item"
                        value={filters.item ? String(filters.item) : ALL}
                        onChange={(value) =>
                            go({ item: value === ALL ? null : Number(value) })
                        }
                        options={[{ value: ALL, label: 'All items' }, ...items]}
                    />
                </div>
                <div className="grid w-48 gap-1.5 text-xs text-muted-foreground">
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
            </div>
            <TaxpayerHeader header={header} />
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Date</TableHead>
                            <TableHead scope="col">Reference</TableHead>
                            <TableHead scope="col">Item code</TableHead>
                            <TableHead scope="col">Item name</TableHead>
                            <TableHead scope="col">Description</TableHead>
                            <TableHead scope="col">Unit</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Qty in
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Qty out
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Unit price
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Amount
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {lines.data.map((line, position) => (
                            <TableRow
                                key={position}
                                className={
                                    line.is_reversal
                                        ? 'bg-destructive/5'
                                        : undefined
                                }
                            >
                                <TableCell>{line.date}</TableCell>
                                <TableCell className="font-mono text-xs">
                                    {line.reference}
                                    {line.is_reversal && (
                                        <StatusBadge
                                            tone="danger"
                                            className="ml-2"
                                        >
                                            Reversal
                                        </StatusBadge>
                                    )}
                                </TableCell>
                                <TableCell className="font-mono text-xs">
                                    {line.item_code}
                                </TableCell>
                                <TableCell>{line.item_name}</TableCell>
                                <TableCell>{line.description}</TableCell>
                                <TableCell>{line.unit}</TableCell>
                                <TableCell className={numCell}>
                                    {line.qty_in ?? ''}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {line.qty_out ?? ''}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {money(line.unit_price)}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {money(line.amount)}
                                </TableCell>
                            </TableRow>
                        ))}
                        {lines.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={10}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No posted movements in this period.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <p className="text-xs text-muted-foreground">
                Posted records only · voids appear as reversing lines, never
                deleted.
            </p>
            <PageNav
                data={lines}
                noun="lines"
                href={(page) => book({ query: query({ page }) }).url}
            />
        </AppLayout>
    );
}
