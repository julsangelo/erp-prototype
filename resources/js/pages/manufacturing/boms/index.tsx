import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import { numCell, PageHeader, TabBar } from '@/components/inventory/shared';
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
import { create, index, show } from '@/routes/manufacturing/boms';
import { bomStatusTones } from '@/types/manufacturing';
import type { BomListRow } from '@/types/manufacturing';

type StatusKey = 'all' | 'draft' | 'active' | 'archived';

export default function BomIndex({
    boms,
    filters,
    statusCounts,
    can,
}: {
    boms: BomListRow[];
    filters: { search: string; status: string };
    statusCounts: Record<StatusKey, number>;
    can: { manage: boolean };
}) {
    const [search, setSearch] = useState(filters.search);
    const status = (filters.status || 'all') as StatusKey;
    const costs = boms.some((bom) => bom.cost_per_unit !== null);

    function visit(next: { search?: string; status?: string }) {
        router.get(
            index().url,
            {
                search: next.search ?? filters.search,
                status: next.status ?? filters.status,
            },
            { preserveState: true, preserveScroll: true, replace: true },
        );
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        visit({ search });
    }

    return (
        <AppLayout
            title="Bills of materials"
            breadcrumbs={[
                { label: 'Manufacturing' },
                { label: 'Bills of materials' },
            ]}
        >
            <PageHeader
                title="Bills of materials"
                subtitle="One active version per product. Orders copy the active version when they are released."
                actions={
                    can.manage && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New BOM</Link>
                        </Button>
                    )
                }
            />
            <form
                onSubmit={submit}
                className="flex flex-wrap items-center gap-2"
                role="search"
            >
                <label htmlFor="bom-search" className="sr-only">
                    BOM code or product
                </label>
                <Input
                    id="bom-search"
                    type="search"
                    value={search}
                    onChange={(event) => setSearch(event.target.value)}
                    placeholder="BOM code or product…"
                    className="h-9 w-72"
                />
                <Button type="submit" size="sm" variant="outline">
                    Search
                </Button>
            </form>
            <TabBar<StatusKey>
                label="BOM status"
                value={status}
                onChange={(key) => visit({ status: key === 'all' ? '' : key })}
                tabs={[
                    { key: 'all', label: 'All', count: statusCounts.all },
                    {
                        key: 'active',
                        label: 'Active',
                        count: statusCounts.active,
                    },
                    { key: 'draft', label: 'Draft', count: statusCounts.draft },
                    {
                        key: 'archived',
                        label: 'Archived',
                        count: statusCounts.archived,
                    },
                ]}
            />
            <div
                id={'panel-' + status}
                role="tabpanel"
                aria-labelledby={'tab-' + status}
                className="min-w-0 rounded-md border border-border"
            >
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">BOM</TableHead>
                            <TableHead scope="col">Product</TableHead>
                            <TableHead scope="col">Version</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Output per batch
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Components
                            </TableHead>
                            <TableHead scope="col">Effective</TableHead>
                            {costs && (
                                <TableHead scope="col" className={numCell}>
                                    Cost per unit (₱)
                                </TableHead>
                            )}
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {boms.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={8}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No bills of materials yet.
                                </TableCell>
                            </TableRow>
                        )}
                        {boms.map((bom) => (
                            <TableRow key={bom.id}>
                                <TableCell>
                                    <Link
                                        href={show(bom.id).url}
                                        className="font-mono text-xs hover:underline"
                                    >
                                        {bom.code}
                                    </Link>
                                </TableCell>
                                <TableCell>
                                    {bom.item}
                                    <span className="block font-mono text-xs text-muted-foreground">
                                        {bom.sku}
                                    </span>
                                </TableCell>
                                <TableCell>v{bom.version}</TableCell>
                                <TableCell className={numCell}>
                                    {bom.output}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {bom.components}
                                </TableCell>
                                <TableCell>
                                    {bom.effective_from ?? '—'}
                                </TableCell>
                                {costs && (
                                    <TableCell className={numCell}>
                                        {money(bom.cost_per_unit)}
                                    </TableCell>
                                )}
                                <TableCell>
                                    <StatusBadge
                                        tone={
                                            bomStatusTones[bom.status] ??
                                            'muted'
                                        }
                                    >
                                        {bom.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                    </TableBody>
                </Table>
            </div>
        </AppLayout>
    );
}
