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
import { show as showOrder } from '@/routes/purchasing/orders';
import { create, index, show } from '@/routes/purchasing/requests';
import { formatDate, pesoExact } from '../format';
import { requestTone } from './tone';

type Filters = {
    search: string;
    status: string;
    per_page: number;
    page: number;
};

type RequestRow = {
    id: number;
    number: string;
    source_label: string;
    requested_by: string | null;
    department: string | null;
    line_count: number;
    /** Null without purchasing.prices.view. */
    est_value: string | null;
    needed_by: string | null;
    orders: { id: number; number: string }[];
    status: string;
    status_label: string;
};

type RequestPage = {
    data: RequestRow[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
};

export default function RequestsIndex({
    requests,
    canViewPrices,
    filters,
    pageSizes,
    statuses,
    statusCounts,
}: {
    requests: RequestPage;
    canViewPrices: boolean;
    filters: Filters;
    pageSizes: number[];
    statuses: { value: string; label: string }[];
    statusCounts: Record<string, number>;
}) {
    const can = useCan();
    const tabs = [{ value: 'all', label: 'All' }, ...statuses];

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
            title="Purchase requests"
            breadcrumbs={[
                { label: 'Purchasing' },
                { label: 'Purchase requests' },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Purchase requests
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        Requests from replenishment, planning and people. An
                        approved request becomes a purchase order.
                    </p>
                </div>
                {can('purchasing.requests.create') && (
                    <Button asChild size="sm">
                        <Link href={create()}>New request</Link>
                    </Button>
                )}
            </div>

            <section aria-label="Purchase requests" className="grid gap-3">
                <div className="flex flex-wrap items-center gap-3">
                    <div
                        role="tablist"
                        aria-label="Status"
                        className="flex flex-wrap rounded-md border border-border p-0.5"
                    >
                        {tabs.map((tab) => (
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
                        className="relative min-w-48 flex-1"
                    >
                        <Label htmlFor="request-search" className="sr-only">
                            Search requests
                        </Label>
                        <Input
                            key={filters.search}
                            type="search"
                            id="request-search"
                            name="search"
                            placeholder="Request number…"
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
                                <TableHead scope="col">Request</TableHead>
                                <TableHead scope="col">Source</TableHead>
                                <TableHead scope="col">Lines</TableHead>
                                {canViewPrices && (
                                    <TableHead
                                        scope="col"
                                        className="text-right"
                                    >
                                        Est. value
                                    </TableHead>
                                )}
                                <TableHead scope="col">Needed by</TableHead>
                                <TableHead scope="col">
                                    Purchase order
                                </TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {requests.data.map((row) => (
                                <TableRow key={row.id}>
                                    <TableCell>
                                        <Link
                                            href={show(row.id)}
                                            className="font-medium hover:underline"
                                        >
                                            {row.number}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">
                                            {[row.requested_by, row.department]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                    </TableCell>
                                    <TableCell>{row.source_label}</TableCell>
                                    <TableCell>
                                        {row.line_count}{' '}
                                        {row.line_count === 1
                                            ? 'line'
                                            : 'lines'}
                                    </TableCell>
                                    {canViewPrices && (
                                        <TableCell className="text-right tabular-nums">
                                            {row.est_value === null
                                                ? '—'
                                                : pesoExact(row.est_value)}
                                        </TableCell>
                                    )}
                                    <TableCell>
                                        {formatDate(row.needed_by)}
                                    </TableCell>
                                    <TableCell>
                                        {row.orders.length === 0 ? (
                                            <span className="text-muted-foreground">
                                                —
                                            </span>
                                        ) : (
                                            <span className="flex flex-wrap gap-x-2">
                                                {row.orders.map((order) => (
                                                    <Link
                                                        key={order.id}
                                                        href={showOrder(
                                                            order.id,
                                                        )}
                                                        className="font-medium tabular-nums hover:underline"
                                                    >
                                                        {order.number}
                                                    </Link>
                                                ))}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                requestTone[row.status] ??
                                                'muted'
                                            }
                                        >
                                            {row.status_label}
                                        </StatusBadge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {requests.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={canViewPrices ? 7 : 6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search ||
                                        filters.status !== 'all'
                                            ? 'No requests match these filters.'
                                            : 'No purchase requests yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p role="status" className="text-sm text-muted-foreground">
                        {requests.total === 0
                            ? '0 requests'
                            : 'Showing ' +
                              requests.from +
                              '–' +
                              requests.to +
                              ' of ' +
                              requests.total}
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
                        {requests.last_page > 1 && (
                            <div className="flex items-center gap-2">
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={requests.current_page <= 1}
                                    onClick={() =>
                                        visit({
                                            page: requests.current_page - 1,
                                        })
                                    }
                                >
                                    Previous
                                </Button>
                                <span className="text-sm text-muted-foreground">
                                    Page {requests.current_page} of{' '}
                                    {requests.last_page}
                                </span>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={
                                        requests.current_page >=
                                        requests.last_page
                                    }
                                    onClick={() =>
                                        visit({
                                            page: requests.current_page + 1,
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
