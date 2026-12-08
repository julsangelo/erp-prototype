import { Link, router } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    numCell,
    PageHeader,
    PageNav,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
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
import AppLayout from '@/layouts/app-layout';
import {
    documentStatusLabels,
    documentStatusTones,
    money,
} from '@/lib/inventory-format';
import { useCan } from '@/lib/permissions';
import { create, index, show } from '@/routes/inventory/documents';
import type {
    DocumentFilters,
    DocumentRow,
    IdOption,
    Option,
    Paginator,
} from '@/types/inventory';

const statusTabs = [
    { key: 'all', label: 'All' },
    { key: 'draft', label: 'Draft' },
    { key: 'for_approval', label: 'For approval' },
    { key: 'posted', label: 'Posted' },
    { key: 'cancelled', label: 'Cancelled' },
];

export default function DocumentsIndex({
    filters,
    statusCounts,
    types,
    warehouses,
    documents,
}: {
    filters: DocumentFilters;
    statusCounts: Record<string, number>;
    types: Option[];
    warehouses?: IdOption[];
    documents: Paginator<DocumentRow>;
}) {
    const can = useCan();
    const link = (query: Partial<DocumentFilters>) =>
        index({ query: { ...filters, ...query } }).url;
    const go = (query: Partial<DocumentFilters>) =>
        router.get(link({ ...query, page: 1 }), {}, { preserveScroll: true });
    const costs = documents.data.some((row) => row.value !== null);

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const read = (name: string) => {
            const value = data.get(name);

            return typeof value === 'string' ? value.trim() : '';
        };

        go({ search: read('search'), from: read('from'), to: read('to') });
    }

    return (
        <AppLayout
            title="Stock documents"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Stock documents' }]}
        >
            <PageHeader
                title="Stock documents"
                subtitle="Receipts, deliveries, transfers, adjustments, scrap and vendor returns."
                actions={
                    can('inventory.documents.create') && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New document</Link>
                        </Button>
                    )
                }
            />

            <section aria-label="Documents list" className="grid gap-3">
                <TabBar
                    label="Status"
                    value={filters.status || 'all'}
                    tabs={statusTabs.map((tab) => ({
                        ...tab,
                        count: statusCounts[tab.key],
                    }))}
                    onChange={(key) => go({ status: key === 'all' ? '' : key })}
                />
                <form
                    onSubmit={search}
                    role="search"
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid min-w-60 flex-1 gap-1">
                        <Label htmlFor="doc-search" className="sr-only">
                            Search documents
                        </Label>
                        <Input
                            key={filters.search}
                            type="search"
                            id="doc-search"
                            name="search"
                            placeholder="Number, item, lot or reference…"
                            defaultValue={filters.search ?? ''}
                            className="h-10"
                        />
                    </div>
                    <div className="w-44">
                        <SelectBox
                            label="Type"
                            className="h-10"
                            value={filters.type || 'all'}
                            options={[
                                { value: 'all', label: 'All types' },
                                ...types,
                            ]}
                            onChange={(value) =>
                                go({ type: value === 'all' ? '' : value })
                            }
                        />
                    </div>
                    {warehouses && warehouses.length > 1 && (
                        <div className="w-48">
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
                                    })
                                }
                            />
                        </div>
                    )}
                    <div className="grid gap-1">
                        <Label htmlFor="doc-from" className="text-xs">
                            Posting date from
                        </Label>
                        <Input
                            id="doc-from"
                            name="from"
                            type="date"
                            defaultValue={filters.from ?? ''}
                            className="h-10"
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="doc-to" className="text-xs">
                            to
                        </Label>
                        <Input
                            id="doc-to"
                            name="to"
                            type="date"
                            defaultValue={filters.to ?? ''}
                            className="h-10"
                        />
                    </div>
                    <Button type="submit" size="sm" variant="outline">
                        Apply
                    </Button>
                </form>

                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Number</TableHead>
                                <TableHead scope="col">Type</TableHead>
                                <TableHead scope="col">Date</TableHead>
                                <TableHead scope="col">From → To</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Lines
                                </TableHead>
                                {costs && (
                                    <TableHead scope="col" className={numCell}>
                                        Value
                                    </TableHead>
                                )}
                                <TableHead scope="col">Created by</TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {documents.data.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        <Link
                                            href={show(row.id).url}
                                            className="font-mono text-xs font-medium hover:underline"
                                        >
                                            {row.number}
                                        </Link>
                                    </TableCell>
                                    <TableCell>{row.type_label}</TableCell>
                                    <TableCell>{row.posting_date}</TableCell>
                                    <TableCell className="font-mono text-xs">
                                        {row.route}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {row.line_count}
                                    </TableCell>
                                    {costs && (
                                        <TableCell className={numCell}>
                                            {money(row.value)}
                                        </TableCell>
                                    )}
                                    <TableCell>{row.created_by}</TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                documentStatusTones[
                                                    row.status
                                                ] ?? 'muted'
                                            }
                                        >
                                            {documentStatusLabels[row.status] ??
                                                row.status}
                                        </StatusBadge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {documents.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={8}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No documents match these filters.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
                <PageNav
                    data={documents}
                    noun="documents"
                    href={(page) => link({ page })}
                />
            </section>
        </AppLayout>
    );
}
