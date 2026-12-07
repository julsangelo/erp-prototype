import { Link, router } from '@inertiajs/react';
import {
    numCell,
    PageHeader,
    PageNav,
    TabBar,
} from '@/components/inventory/shared';
import { currencySymbol } from '@/components/purchasing/invoice-parts';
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
import { debitMemoTones } from '@/lib/supplier-invoices';
import { index, show } from '@/routes/purchasing/debit-memos';
import { show as invoiceShow } from '@/routes/purchasing/invoices';
import type { DebitMemoIndexProps } from '@/types/supplier-invoices';

export default function DebitMemosIndex({
    status,
    statusTabs,
    canViewPrices,
    memos,
}: DebitMemoIndexProps) {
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
            title="Debit memos"
            breadcrumbs={[{ label: 'Purchasing' }, { label: 'Debit memos' }]}
        >
            <PageHeader
                title="Debit memos"
                subtitle="Claims against suppliers for over-billing and returned goods. Accounts payable applies them when paying."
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
                            <TableHead scope="col">Debit memo</TableHead>
                            <TableHead scope="col">Supplier</TableHead>
                            <TableHead scope="col">Source</TableHead>
                            <TableHead scope="col">Raised</TableHead>
                            {canViewPrices && (
                                <TableHead scope="col" className={numCell}>
                                    Total incl. VAT
                                </TableHead>
                            )}
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {memos.data.map((memo) => (
                            <TableRow key={memo.id}>
                                <TableCell>
                                    <Link
                                        href={show(memo.id).url}
                                        className="font-medium tabular-nums hover:underline"
                                    >
                                        {memo.number}
                                    </Link>
                                </TableCell>
                                <TableCell>
                                    {memo.supplier?.name ?? '—'}
                                </TableCell>
                                <TableCell>
                                    {memo.invoice ? (
                                        <Link
                                            href={
                                                invoiceShow(memo.invoice.id).url
                                            }
                                            className="tabular-nums hover:underline"
                                        >
                                            {memo.invoice.number}
                                        </Link>
                                    ) : (
                                        memo.source
                                    )}
                                </TableCell>
                                <TableCell className="tabular-nums">
                                    {dayMonth(
                                        memo.created_at?.slice(0, 10) ?? null,
                                    )}
                                </TableCell>
                                {canViewPrices && (
                                    <TableCell className={numCell}>
                                        {memo.total === null
                                            ? '—'
                                            : currencySymbol(memo.currency) +
                                              memo.total}
                                    </TableCell>
                                )}
                                <TableCell>
                                    <StatusBadge
                                        tone={debitMemoTones[memo.status]}
                                    >
                                        {memo.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {memos.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={canViewPrices ? 6 : 5}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No debit memos yet.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <PageNav
                data={memos}
                noun="debit memos"
                href={(page) => link({ page })}
            />
        </AppLayout>
    );
}
