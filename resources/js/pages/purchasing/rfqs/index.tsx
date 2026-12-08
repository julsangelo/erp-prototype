import { Link, router } from '@inertiajs/react';
import { PageHeader, PageNav, TabBar } from '@/components/inventory/shared';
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
import { rfqTones } from '@/lib/sourcing';
import { show as requestShow } from '@/routes/purchasing/requests';
import { create, index, show } from '@/routes/purchasing/rfqs';
import type { RfqIndexProps } from '@/types/sourcing';
import { formatDate } from '../format';

export default function RfqIndex({
    status,
    statusTabs,
    canManage,
    rfqs,
}: RfqIndexProps) {
    const link = (patch: { status?: string; page?: number }) =>
        index({
            query: {
                status:
                    (patch.status ?? status) === 'all'
                        ? undefined
                        : (patch.status ?? status),
                page: patch.page,
            },
        }).url;

    return (
        <AppLayout
            title="Quotations"
            breadcrumbs={[{ label: 'Purchasing' }, { label: 'RFQs' }]}
        >
            <PageHeader
                title="Quotations (RFQ)"
                subtitle="Ask several suppliers for a price, compare the replies side by side and award one."
                actions={
                    canManage && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New RFQ</Link>
                        </Button>
                    )
                }
            />

            <TabBar
                label="Status"
                value={status}
                tabs={statusTabs.map((tab) => ({
                    key: tab.value,
                    label: tab.label,
                    count: tab.count,
                }))}
                onChange={(key) =>
                    router.get(
                        link({ status: key }),
                        {},
                        { preserveScroll: true },
                    )
                }
            />

            <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">RFQ</TableHead>
                            <TableHead scope="col">Items</TableHead>
                            <TableHead scope="col">Purchase request</TableHead>
                            <TableHead scope="col">Reply by</TableHead>
                            <TableHead scope="col">Replies</TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rfqs.data.map((row) => (
                            <TableRow key={row.id}>
                                <TableCell>
                                    <Link
                                        href={show(row.id).url}
                                        className="font-medium tabular-nums hover:underline"
                                    >
                                        {row.number}
                                    </Link>
                                </TableCell>
                                <TableCell className="max-w-64 truncate">
                                    {row.items}
                                </TableCell>
                                <TableCell>
                                    {row.request ? (
                                        <Link
                                            href={
                                                requestShow(row.request.id).url
                                            }
                                            className="tabular-nums hover:underline"
                                        >
                                            {row.request.number}
                                        </Link>
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {formatDate(row.reply_by)}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {row.replied} of {row.suppliers}
                                </TableCell>
                                <TableCell>
                                    <StatusBadge tone={rfqTones[row.status]}>
                                        {row.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {rfqs.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={6}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No quotation requests yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <PageNav
                data={rfqs}
                noun="quotation requests"
                href={(page) => link({ page })}
            />
        </AppLayout>
    );
}
