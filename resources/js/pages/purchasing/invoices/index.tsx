import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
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
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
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
import { useCan } from '@/lib/permissions';
import { dayMonth } from '@/lib/purchase-orders';
import { invoiceStatusTones, matchTones } from '@/lib/supplier-invoices';
import { create, exportEwt, index, show } from '@/routes/purchasing/invoices';
import { show as orderShow } from '@/routes/purchasing/orders';
import type { SupplierInvoiceIndexProps } from '@/types/supplier-invoices';

type Filters = SupplierInvoiceIndexProps['filters'];

export default function SupplierInvoicesIndex({
    filters,
    statusTabs,
    canViewPrices,
    suppliers,
    exportDefaults,
    invoices,
}: SupplierInvoiceIndexProps) {
    const can = useCan();
    const query = (patch: Partial<Filters>) => {
        const merged = { ...filters, ...patch };

        return {
            search: merged.search || undefined,
            status: merged.status === 'all' ? undefined : merged.status,
            supplier: merged.supplier ?? undefined,
            per_page: merged.per_page,
            page: merged.page,
        };
    };
    const link = (patch: Partial<Filters>) =>
        index({ query: query(patch) }).url;
    const go = (patch: Partial<Filters>) =>
        router.get(link({ ...patch, page: 1 }), {}, { preserveScroll: true });

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const value = new FormData(event.currentTarget).get('search');
        go({ search: typeof value === 'string' ? value.trim() : '' });
    }

    return (
        <AppLayout
            title="Supplier invoices"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Supplier invoices' },
            ]}
        >
            <PageHeader
                title="Supplier invoices"
                subtitle="Invoices matched against the purchase order and what was received."
                actions={
                    <>
                        {can('accounting.journals.post') && (
                            <EwtExportDialog
                                defaults={exportDefaults}
                                suppliers={suppliers}
                            />
                        )}
                        {can('purchasing.orders.create') && (
                            <Button asChild size="sm">
                                <Link href={create().url}>Record invoice</Link>
                            </Button>
                        )}
                    </>
                }
            />

            <section aria-label="Supplier invoice list" className="grid gap-3">
                <form
                    onSubmit={search}
                    role="search"
                    className="flex flex-wrap items-end gap-3"
                >
                    <div className="grid min-w-60 flex-1 gap-1">
                        <Label htmlFor="si-search" className="sr-only">
                            Search supplier invoices
                        </Label>
                        <Input
                            key={filters.search}
                            type="search"
                            id="si-search"
                            name="search"
                            placeholder="SI no., supplier invoice no., supplier or PO…"
                            defaultValue={filters.search}
                            maxLength={100}
                            className="h-10"
                        />
                    </div>
                    <div className="w-52">
                        <SelectBox
                            label="Supplier"
                            className="h-10"
                            value={
                                filters.supplier === null
                                    ? 'all'
                                    : String(filters.supplier)
                            }
                            options={[
                                { value: 'all', label: 'All suppliers' },
                                ...suppliers.map((supplier) => ({
                                    value: String(supplier.id),
                                    label: supplier.name,
                                })),
                            ]}
                            onChange={(value) =>
                                go({
                                    supplier:
                                        value === 'all' ? null : Number(value),
                                })
                            }
                        />
                    </div>
                </form>

                <TabBar
                    label="Status"
                    value={filters.status}
                    tabs={statusTabs
                        .filter(
                            (tab) =>
                                tab.value === 'all' ||
                                tab.count > 0 ||
                                tab.value === filters.status,
                        )
                        .map((tab) => ({
                            key: tab.value,
                            label: tab.label,
                            count: tab.count,
                        }))}
                    onChange={(key) => go({ status: key })}
                />

                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Invoice</TableHead>
                                <TableHead scope="col">Supplier</TableHead>
                                <TableHead scope="col">PO</TableHead>
                                <TableHead scope="col">Dated</TableHead>
                                <TableHead scope="col">Due</TableHead>
                                {canViewPrices && (
                                    <TableHead scope="col" className={numCell}>
                                        Total incl. VAT
                                    </TableHead>
                                )}
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {invoices.data.map((invoice) => (
                                <TableRow key={invoice.id}>
                                    <TableCell>
                                        <Link
                                            href={show(invoice.id).url}
                                            className="font-medium tabular-nums hover:underline"
                                        >
                                            {invoice.number}
                                        </Link>
                                        <span className="block font-mono text-xs text-muted-foreground">
                                            {invoice.supplier_invoice_no}
                                        </span>
                                    </TableCell>
                                    <TableCell>{invoice.supplier}</TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-x-2">
                                            {invoice.orders.map((order) => (
                                                <Link
                                                    key={order.id}
                                                    href={
                                                        orderShow(order.id).url
                                                    }
                                                    className="tabular-nums hover:underline"
                                                >
                                                    {order.number}
                                                </Link>
                                            ))}
                                        </div>
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {dayMonth(invoice.invoice_date)}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {dayMonth(invoice.due_date)}
                                    </TableCell>
                                    {canViewPrices && (
                                        <TableCell className={numCell}>
                                            {invoice.total === null
                                                ? '—'
                                                : (invoice.currency !== 'PHP'
                                                      ? invoice.currency + ' '
                                                      : '₱') + invoice.total}
                                        </TableCell>
                                    )}
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            <StatusBadge
                                                tone={
                                                    invoiceStatusTones[
                                                        invoice.status
                                                    ]
                                                }
                                            >
                                                {invoice.status_label}
                                            </StatusBadge>
                                            {invoice.exception_type &&
                                                invoice.status !== 'posted' && (
                                                    <StatusBadge
                                                        tone={
                                                            matchTones[
                                                                invoice
                                                                    .exception_type
                                                            ]
                                                        }
                                                    >
                                                        {
                                                            invoice.exception_label
                                                        }
                                                    </StatusBadge>
                                                )}
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {invoices.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={canViewPrices ? 7 : 6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search ||
                                        filters.supplier !== null ||
                                        filters.status !== 'all'
                                            ? 'No supplier invoices match these filters.'
                                            : 'No supplier invoices yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>

                <PageNav
                    data={invoices}
                    noun="invoices"
                    href={(page) => link({ page })}
                />

                <p className="text-xs text-muted-foreground">
                    Within tolerance, invoices match by themselves. Posting
                    writes Dr GRNI, Dr input VAT, Dr price variance / Cr
                    accounts payable; EWT is withheld at payment.
                </p>
            </section>
        </AppLayout>
    );
}

function EwtExportDialog({
    defaults,
    suppliers,
}: {
    defaults: { from: string; to: string };
    suppliers: { id: number; name: string }[];
}) {
    const [from, setFrom] = useState(defaults.from);
    const [to, setTo] = useState(defaults.to);
    const [supplier, setSupplier] = useState('all');
    const href = exportEwt({
        query: {
            from,
            to,
            supplier: supplier === 'all' ? undefined : supplier,
        },
    }).url;

    return (
        <AlertDialog>
            <AlertDialogTrigger asChild>
                <Button size="sm" variant="outline">
                    Export EWT for 2307
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Export EWT for 2307</AlertDialogTitle>
                    <AlertDialogDescription>
                        One row per posted invoice line with withholding tax,
                        amounts in pesos. Voided invoices are left out.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <div className="grid gap-3 sm:grid-cols-2">
                    <div className="grid gap-1">
                        <Label htmlFor="ewt-from">Invoice date from</Label>
                        <Input
                            id="ewt-from"
                            type="date"
                            value={from}
                            onChange={(event) => setFrom(event.target.value)}
                            className="h-10"
                        />
                    </div>
                    <div className="grid gap-1">
                        <Label htmlFor="ewt-to">to</Label>
                        <Input
                            id="ewt-to"
                            type="date"
                            value={to}
                            onChange={(event) => setTo(event.target.value)}
                            className="h-10"
                        />
                    </div>
                    <div className="grid gap-1 sm:col-span-2">
                        <Label htmlFor="ewt-supplier">Supplier</Label>
                        <SelectBox
                            id="ewt-supplier"
                            className="h-10"
                            value={supplier}
                            options={[
                                { value: 'all', label: 'All suppliers' },
                                ...suppliers.map((row) => ({
                                    value: String(row.id),
                                    label: row.name,
                                })),
                            ]}
                            onChange={setSupplier}
                        />
                    </div>
                </div>
                <AlertDialogFooter>
                    <AlertDialogCancel>Close</AlertDialogCancel>
                    <Button asChild>
                        <a href={href}>Download CSV</a>
                    </Button>
                </AlertDialogFooter>
            </AlertDialogContent>
        </AlertDialog>
    );
}
