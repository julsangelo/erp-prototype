import { Link, router } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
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
import { create, index, show } from '@/routes/purchasing/suppliers';

type Filters = {
    search: string;
    status: string;
    per_page: number;
    page: number;
};

type SupplierRow = {
    id: number;
    code: string;
    name: string;
    trade_name: string | null;
    tin: string | null;
    vat_status_label: string;
    city: string | null;
    payment_terms_days: number;
    currency: string;
    match_mode_label: string;
    default_line_type_label: string;
    is_preferred: boolean;
    status: string;
    status_label: string;
};

type SupplierPage = {
    data: SupplierRow[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
};

const statusTabs = [
    { value: 'active', label: 'Active' },
    { value: 'archived', label: 'Archived' },
    { value: 'all', label: 'All' },
] as const;

export default function SuppliersIndex({
    suppliers,
    filters,
    pageSizes,
    statusCounts,
}: {
    suppliers: SupplierPage;
    filters: Filters;
    pageSizes: number[];
    statusCounts: Record<string, number>;
}) {
    const can = useCan();

    function visit(query: Partial<Filters>) {
        router.get(
            index({ query: { ...filters, page: 1, ...query } }).url,
            {},
            { preserveScroll: true },
        );
    }

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const input = new FormData(event.currentTarget).get('search');
        visit({ search: typeof input === 'string' ? input.trim() : '' });
    }

    return (
        <AppLayout
            title="Suppliers"
            breadcrumbs={[{ label: 'Purchasing' }, { label: 'Suppliers' }]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Suppliers
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Tax registration, payment terms and matching rules for
                        every supplier.
                    </p>
                </div>
                {can('purchasing.suppliers.manage') && (
                    <Button asChild size="sm">
                        <Link href={create()}>New supplier</Link>
                    </Button>
                )}
            </div>

            <section aria-label="Suppliers" className="grid gap-3">
                <div className="flex flex-wrap items-center gap-3">
                    <div
                        role="tablist"
                        aria-label="Status"
                        className="flex rounded-md border border-border p-0.5"
                    >
                        {statusTabs.map((tab) => (
                            <button
                                key={tab.value}
                                type="button"
                                role="tab"
                                aria-selected={filters.status === tab.value}
                                onClick={() => visit({ status: tab.value })}
                                className={
                                    'flex items-center gap-1.5 rounded px-2.5 py-1 text-sm ' +
                                    (filters.status === tab.value
                                        ? 'bg-muted font-medium'
                                        : 'text-muted-foreground hover:text-foreground')
                                }
                            >
                                {tab.label}
                                <span className="text-xs text-muted-foreground">
                                    {statusCounts[tab.value] ?? 0}
                                </span>
                            </button>
                        ))}
                    </div>
                    <form
                        onSubmit={search}
                        role="search"
                        className="relative min-w-64 flex-1"
                    >
                        <Label htmlFor="supplier-search" className="sr-only">
                            Search suppliers
                        </Label>
                        <Input
                            key={filters.search}
                            type="search"
                            id="supplier-search"
                            name="search"
                            placeholder="Name, code or TIN…"
                            defaultValue={filters.search}
                            maxLength={254}
                            className="h-10 w-full"
                        />
                    </form>
                </div>

                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Supplier</TableHead>
                                <TableHead scope="col">TIN</TableHead>
                                <TableHead scope="col">VAT</TableHead>
                                <TableHead scope="col">Terms</TableHead>
                                <TableHead scope="col">Matching</TableHead>
                                <TableHead scope="col">Default line</TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {suppliers.data.map((supplier) => (
                                <TableRow key={supplier.id}>
                                    <TableCell>
                                        <Link
                                            href={show(supplier.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {supplier.name}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {supplier.code}
                                            {supplier.city
                                                ? ' · ' + supplier.city
                                                : ''}
                                        </p>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground tabular-nums">
                                        {supplier.tin ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        {supplier.vat_status_label}
                                    </TableCell>
                                    <TableCell>
                                        {supplier.payment_terms_days} days ·{' '}
                                        {supplier.currency}
                                    </TableCell>
                                    <TableCell>
                                        {supplier.match_mode_label}
                                    </TableCell>
                                    <TableCell>
                                        {supplier.default_line_type_label}
                                    </TableCell>
                                    <TableCell>
                                        <div className="flex flex-wrap gap-1">
                                            {supplier.is_preferred && (
                                                <StatusBadge tone="info">
                                                    Preferred
                                                </StatusBadge>
                                            )}
                                            <StatusBadge
                                                tone={
                                                    supplier.status === 'active'
                                                        ? 'success'
                                                        : 'muted'
                                                }
                                            >
                                                {supplier.status_label}
                                            </StatusBadge>
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {suppliers.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={7}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search
                                            ? 'No suppliers match your search.'
                                            : 'No suppliers yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p role="status" className="text-sm text-muted-foreground">
                        {suppliers.total === 0
                            ? '0 suppliers'
                            : 'Showing ' +
                              suppliers.from +
                              '–' +
                              suppliers.to +
                              ' of ' +
                              suppliers.total}
                    </p>
                    <div className="flex flex-wrap items-center gap-3">
                        <div className="flex items-center gap-2">
                            <Label
                                htmlFor="rows-per-page"
                                className="text-muted-foreground"
                            >
                                Rows per page
                            </Label>
                            <Select
                                value={String(filters.per_page)}
                                onValueChange={(value) =>
                                    visit({ per_page: Number(value) })
                                }
                            >
                                <SelectTrigger id="rows-per-page" size="sm">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent position="popper">
                                    {pageSizes.map((size) => (
                                        <SelectItem
                                            key={size}
                                            value={String(size)}
                                        >
                                            {size}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        {suppliers.last_page > 1 && (
                            <div className="flex items-center gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={suppliers.current_page <= 1}
                                    onClick={() =>
                                        visit({
                                            page: suppliers.current_page - 1,
                                        })
                                    }
                                >
                                    Previous
                                </Button>
                                <span className="text-sm text-muted-foreground">
                                    Page {suppliers.current_page} of{' '}
                                    {suppliers.last_page}
                                </span>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        suppliers.current_page >=
                                        suppliers.last_page
                                    }
                                    onClick={() =>
                                        visit({
                                            page: suppliers.current_page + 1,
                                        })
                                    }
                                >
                                    Next
                                </Button>
                            </div>
                        )}
                    </div>
                </div>
            </section>
        </AppLayout>
    );
}
