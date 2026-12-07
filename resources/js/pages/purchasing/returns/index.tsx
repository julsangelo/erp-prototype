import { Link, router } from '@inertiajs/react';
import {
    numCell,
    PageHeader,
    PageNav,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { dayMonth } from '@/lib/purchase-orders';
import { returnTones } from '@/lib/vendor-returns';
import { show as orderShow } from '@/routes/purchasing/orders';
import { index, show } from '@/routes/purchasing/returns';
import type { VendorReturnIndexProps } from '@/types/vendor-returns';

export default function ReturnsIndex({
    status,
    statusTabs,
    canViewPrices,
    returns,
}: VendorReturnIndexProps) {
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
            title="Returns to vendor"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Returns to vendor' },
            ]}
        >
            <PageHeader
                title="Returns to vendor"
                subtitle="Goods sent back to the supplier, settled by debit memo, replacement or refund. Start a return from a purchase order that has been received."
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
                            <TableHead scope="col">Return</TableHead>
                            <TableHead scope="col">Supplier</TableHead>
                            <TableHead scope="col">Purchase order</TableHead>
                            <TableHead scope="col">Settlement</TableHead>
                            <TableHead scope="col">Raised</TableHead>
                            {canViewPrices && (
                                <TableHead scope="col" className={numCell}>
                                    Value incl. VAT
                                </TableHead>
                            )}
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {returns.data.map((row) => (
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
                                <TableCell>
                                    {row.order ? (
                                        <Link
                                            href={orderShow(row.order.id).url}
                                            className="tabular-nums hover:underline"
                                        >
                                            {row.order.number}
                                        </Link>
                                    ) : (
                                        '—'
                                    )}
                                </TableCell>
                                <TableCell>{row.settlement_label}</TableCell>
                                <TableCell className="tabular-nums">
                                    {dayMonth(
                                        row.created_at?.slice(0, 10) ?? null,
                                    )}
                                </TableCell>
                                {canViewPrices && (
                                    <TableCell className={numCell}>
                                        {row.total === null
                                            ? '—'
                                            : '₱' + row.total}
                                    </TableCell>
                                )}
                                <TableCell>
                                    <StatusBadge tone={returnTones[row.status]}>
                                        {row.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {returns.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={canViewPrices ? 7 : 6}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No returns to vendor yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <PageNav
                data={returns}
                noun="returns"
                href={(page) => link({ page })}
            />
        </AppLayout>
    );
}
