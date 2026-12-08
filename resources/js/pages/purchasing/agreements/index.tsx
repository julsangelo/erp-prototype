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
import { agreementTones } from '@/lib/sourcing';
import { create, index, show } from '@/routes/purchasing/agreements';
import type { AgreementIndexProps } from '@/types/sourcing';
import { formatDate } from '../format';

export default function AgreementIndex({
    status,
    statusTabs,
    canManage,
    agreements,
}: AgreementIndexProps) {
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
            title="Blanket agreements"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Blanket agreements' },
            ]}
        >
            <PageHeader
                title="Blanket agreements"
                subtitle="One price for the period, released in call-offs on purchase orders."
                actions={
                    canManage && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New agreement</Link>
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
                            <TableHead scope="col">Agreement</TableHead>
                            <TableHead scope="col">Supplier</TableHead>
                            <TableHead scope="col">Items</TableHead>
                            <TableHead scope="col">Valid</TableHead>
                            <TableHead scope="col">Called off</TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {agreements.data.map((row) => (
                            <TableRow key={row.id}>
                                <TableCell>
                                    <Link
                                        href={show(row.id).url}
                                        className="font-medium tabular-nums hover:underline"
                                    >
                                        {row.number}
                                    </Link>
                                </TableCell>
                                <TableCell>{row.supplier ?? '—'}</TableCell>
                                <TableCell className="max-w-64 truncate">
                                    {row.items}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {formatDate(row.valid_from)} –{' '}
                                    {formatDate(row.valid_to)}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {row.called_off_pct}%
                                </TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={agreementTones[row.status]}
                                    >
                                        {row.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {agreements.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={6}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No blanket agreements yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <PageNav
                data={agreements}
                noun="agreements"
                href={(page) => link({ page })}
            />
        </AppLayout>
    );
}
