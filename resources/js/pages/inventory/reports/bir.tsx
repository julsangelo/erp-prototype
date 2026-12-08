import { router } from '@inertiajs/react';
import {
    numCell,
    PageHeader,
    SelectBox,
    TabBar,
    TaxpayerHeader,
} from '@/components/inventory/shared';
import type { TaxpayerHeaderData } from '@/components/inventory/shared';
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
import { money } from '@/lib/inventory-format';
import { bir, birDeclaration, birExport } from '@/routes/inventory/reports';

type BirRow = {
    code: string;
    description: string;
    uom: string;
    opening: string;
    in: string;
    out: string;
    closing: string;
    unit_cost: string | null;
    total: string | null;
};

export default function BirInventoryList({
    filters,
    years,
    header,
    tabs,
    rows,
    total,
    dueDate,
}: {
    filters: { year: number; tab: string };
    years: number[];
    header: TaxpayerHeaderData;
    tabs: { key: string; label: string; count: number }[];
    rows: BirRow[];
    total: string | null;
    dueDate: string;
}) {
    const wip = filters.tab === 'wip';

    return (
        <AppLayout
            title="BIR inventory list"
            breadcrumbs={[
                { label: 'Reports' },
                { label: 'BIR inventory list' },
            ]}
        >
            <PageHeader
                title="BIR inventory list"
                subtitle="Annual inventory list by class, with the taxpayer header, ready to export."
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button asChild size="sm" variant="outline">
                            <a
                                href={
                                    birDeclaration({
                                        query: { year: filters.year },
                                    }).url
                                }
                            >
                                Sworn declaration (.docx)
                            </a>
                        </Button>
                        <Button asChild size="sm">
                            <a
                                href={
                                    birExport({ query: { year: filters.year } })
                                        .url
                                }
                            >
                                Export .xlsx (4 tabs)
                            </a>
                        </Button>
                    </div>
                }
            />
            <div className="flex flex-wrap items-end gap-4">
                <div className="grid w-56 gap-1.5 text-xs text-muted-foreground">
                    Year
                    <SelectBox
                        label="Year"
                        value={String(filters.year)}
                        onChange={(value) =>
                            router.get(
                                bir({
                                    query: { year: value, tab: filters.tab },
                                }).url,
                            )
                        }
                        options={years.map((year) => ({
                            value: String(year),
                            label: year + ' (1 Jan – 31 Dec)',
                        }))}
                    />
                </div>
                <p className="text-sm text-muted-foreground">
                    Due {dueDate} · soft copy + notarised sworn declaration
                </p>
            </div>
            <TaxpayerHeader header={header} />
            <TabBar
                label="Inventory class"
                value={filters.tab}
                tabs={tabs}
                onChange={(tab) =>
                    router.get(bir({ query: { year: filters.year, tab } }).url)
                }
            />
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">
                                {wip ? 'Production order' : 'Item code'}
                            </TableHead>
                            <TableHead scope="col">
                                {wip ? 'Item' : 'Description'}
                            </TableHead>
                            <TableHead scope="col">UoM</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Opening qty
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                {wip ? 'Planned' : 'In'}
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                {wip ? 'Produced' : 'Out'}
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                {wip ? 'In process' : 'Closing qty'}
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Unit cost
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Total cost
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow key={row.code}>
                                <TableCell className="font-mono text-xs">
                                    {row.code}
                                </TableCell>
                                <TableCell>{row.description}</TableCell>
                                <TableCell>{row.uom}</TableCell>
                                <TableCell className={numCell}>
                                    {row.opening}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.in}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.out}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.closing}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {money(row.unit_cost)}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {money(row.total)}
                                </TableCell>
                            </TableRow>
                        ))}
                        {rows.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={9}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    {wip
                                        ? 'No production orders in process at year end.'
                                        : 'No items in this class for the year.'}
                                </TableCell>
                            </TableRow>
                        )}
                        <TableRow className="font-semibold">
                            <TableCell colSpan={8}>Total</TableCell>
                            <TableCell className={numCell}>
                                {money(total)}
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
            <p className="text-xs text-muted-foreground">
                Columns follow RR 5-2015 / RMC 57-2015. Confirm the current
                template with your accountant before filing. The sworn
                declaration (.docx) carries the same totals; sign it before a
                notary.
            </p>
        </AppLayout>
    );
}
