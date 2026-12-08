import { Link, router } from '@inertiajs/react';
import {
    numCell,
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
import { landedCostTones } from '@/lib/landed-costs';
import { dayMonth } from '@/lib/purchase-orders';
import { create, index, show } from '@/routes/purchasing/landed-costs';
import type { LandedCostIndexProps } from '@/types/landed-costs';

export default function LandedCostsIndex({
    kind,
    kindTabs,
    status,
    statusTabs,
    canViewPrices,
    canCreate,
    landedCosts,
}: LandedCostIndexProps) {
    const link = (patch: { kind?: string; status?: string; page?: number }) => {
        const nextStatus = patch.kind ? 'all' : (patch.status ?? status);

        return index({
            query: {
                kind: patch.kind ?? kind,
                status: nextStatus === 'all' ? undefined : nextStatus,
                page: patch.page,
            },
        }).url;
    };
    const noun = kind === 'import' ? 'import shipment' : 'landed cost';

    return (
        <AppLayout
            title="Import shipments"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Import shipments' },
            ]}
        >
            <PageHeader
                title="Import shipments and landed costs"
                subtitle="Freight, duties, brokerage and handling added to what received stock cost. Import VAT goes to input VAT, never into stock."
                actions={
                    canCreate && (
                        <Button asChild size="sm">
                            <Link href={create({ query: { kind } }).url}>
                                New {noun}
                            </Link>
                        </Button>
                    )
                }
            />

            <TabBar
                label="Kind"
                value={kind}
                tabs={kindTabs.map((tab) => ({
                    key: tab.value,
                    label: tab.label,
                    count: tab.count,
                }))}
                onChange={(key) =>
                    router.get(
                        link({ kind: key }),
                        {},
                        { preserveScroll: true },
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
                            <TableHead scope="col">Number</TableHead>
                            <TableHead scope="col">Reference</TableHead>
                            <TableHead scope="col">Split by</TableHead>
                            <TableHead scope="col">Posting date</TableHead>
                            {canViewPrices && (
                                <>
                                    <TableHead scope="col" className={numCell}>
                                        Added to cost (₱)
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Input VAT (₱)
                                    </TableHead>
                                </>
                            )}
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {landedCosts.data.map((row) => (
                            <TableRow key={row.id}>
                                <TableCell>
                                    <Link
                                        href={show(row.id).url}
                                        className="font-medium tabular-nums hover:underline"
                                    >
                                        {row.number}
                                    </Link>
                                </TableCell>
                                <TableCell>{row.reference ?? '—'}</TableCell>
                                <TableCell>{row.split_label}</TableCell>
                                <TableCell className="tabular-nums">
                                    {dayMonth(row.posting_date)}
                                </TableCell>
                                {canViewPrices && (
                                    <>
                                        <TableCell className={numCell}>
                                            {row.total_cost}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.total_input_vat}
                                        </TableCell>
                                    </>
                                )}
                                <TableCell>
                                    <StatusBadge
                                        tone={landedCostTones[row.status]}
                                    >
                                        {row.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {landedCosts.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={canViewPrices ? 7 : 5}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No {noun}s yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <PageNav
                data={landedCosts}
                noun="documents"
                href={(page) => link({ page })}
            />
        </AppLayout>
    );
}
