import { Link, router } from '@inertiajs/react';
import {
    cleanQuery,
    PageHeader,
    PageNav,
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
import { useCan } from '@/lib/permissions';
import { create, index, show } from '@/routes/inventory/counts';
import type { Option, Paginator } from '@/types/inventory';
import { countStatusTones } from '@/lib/inventory-format';

type CountRow = {
    id: number;
    number: string;
    name: string;
    type_label: string;
    scope: string;
    status: string;
    lines_total: number;
    lines_counted: number;
    snapshot_at: string | null;
    created_by: string;
};

export default function CountsIndex({
    counts,
    filters,
    statuses,
}: {
    counts: Paginator<CountRow>;
    filters: { status: string; search: string };
    statuses: Option[];
}) {
    const can = useCan();
    const labels = Object.fromEntries(statuses.map((s) => [s.value, s.label]));

    return (
        <AppLayout
            title="Stock counts"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Stock counts' }]}
        >
            <PageHeader
                title="Stock counts"
                subtitle="Full and cycle counts. Expected quantities are frozen when the count starts; variances post as one adjustment after approval."
                actions={
                    can('inventory.documents.create') && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New count</Link>
                        </Button>
                    )
                }
            />
            <TabBar
                label="Status"
                value={filters.status || 'all'}
                tabs={[{ key: 'all', label: 'All' }].concat(
                    statuses.map((s) => ({ key: s.value, label: s.label })),
                )}
                onChange={(key) =>
                    router.get(
                        index({
                            query: cleanQuery({
                                status: key === 'all' ? '' : key,
                                search: filters.search,
                            }),
                        }).url,
                    )
                }
            />
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Count</TableHead>
                            <TableHead scope="col">Name</TableHead>
                            <TableHead scope="col">Scope</TableHead>
                            <TableHead scope="col">Counted</TableHead>
                            <TableHead scope="col">Snapshot</TableHead>
                            <TableHead scope="col">Created by</TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {counts.data.map((count) => (
                            <TableRow key={count.id}>
                                <TableCell>
                                    <Link
                                        href={show(count.id).url}
                                        className="font-mono text-xs hover:underline"
                                    >
                                        {count.number}
                                    </Link>
                                </TableCell>
                                <TableCell>
                                    {count.name}
                                    <span className="ml-2 text-xs text-muted-foreground">
                                        {count.type_label}
                                    </span>
                                </TableCell>
                                <TableCell className="font-mono text-xs">
                                    {count.scope}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {count.lines_counted} of {count.lines_total}
                                </TableCell>
                                <TableCell>
                                    {count.snapshot_at ?? '—'}
                                </TableCell>
                                <TableCell>{count.created_by}</TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={
                                            countStatusTones[count.status] ??
                                            'muted'
                                        }
                                    >
                                        {labels[count.status] ?? count.status}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {counts.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={7}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No stock counts yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <PageNav
                data={counts}
                noun="counts"
                href={(page) =>
                    index({
                        query: cleanQuery({
                            status: filters.status,
                            search: filters.search,
                            page,
                        }),
                    }).url
                }
            />
        </AppLayout>
    );
}
