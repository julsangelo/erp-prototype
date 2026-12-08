import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import StatusBadge from '@/components/status-badge';
import type { StatusTone } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Pagination,
    PaginationContent,
    PaginationEllipsis,
    PaginationItem,
    PaginationLink,
} from '@/components/ui/pagination';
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
import { exportMethod as exportCsv, index } from '@/routes/activity';

type Filters = {
    search: string | null;
    user_id: number | string | null;
    module: string | null;
    from: string | null;
    to: string | null;
    page: number;
    per_page: number;
};

type Change = { field: string; before: unknown; after: unknown };

type Entry = {
    id: number;
    created_at: string;
    user: { id: number; name: string; role: string | null } | null;
    event: string;
    action: string;
    module: string;
    description: string;
    subject: { type: string; id: number | string; label: string } | null;
    changes: Change[];
    ip_address: string | null;
};

type EntryPage = {
    data: Entry[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
};

const ANY = 'all';

const actionTones: Record<string, StatusTone> = {
    created: 'success',
    posted: 'success',
    approved: 'success',
    released: 'success',
    updated: 'muted',
    deleted: 'danger',
    reversed: 'danger',
    rejected: 'danger',
};

const dateTime = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'short',
});
const dateTimeSeconds = new Intl.DateTimeFormat('en-GB', {
    dateStyle: 'medium',
    timeStyle: 'medium',
});

function titleCase(value: string) {
    const text = value.replaceAll('_', ' ');

    return text.charAt(0).toUpperCase() + text.slice(1);
}

function display(value: unknown) {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    if (typeof value === 'object') {
        return JSON.stringify(value);
    }

    return typeof value === 'string'
        ? value
        : String(value as number | boolean);
}

function activeFilters(filters: Filters) {
    const query: Record<string, string | number> = {};

    for (const key of ['search', 'user_id', 'module', 'from', 'to'] as const) {
        const value = filters[key];

        if (value !== null && value !== '') {
            query[key] = value;
        }
    }

    return query;
}

export default function ActivityIndex({
    filters,
    users,
    modules,
    entries,
    pageSizes,
}: {
    filters: Filters;
    users: { id: number; name: string }[];
    modules: { value: string; label: string }[];
    entries: EntryPage;
    pageSizes: number[];
}) {
    const [userId, setUserId] = useState(
        filters.user_id ? String(filters.user_id) : ANY,
    );
    const [module, setModule] = useState(filters.module || ANY);
    const [action, setAction] = useState(ANY);
    const [selectedId, setSelectedId] = useState<number | null>(null);

    const base = { per_page: filters.per_page };
    const actions = Array.from(
        new Set(entries.data.map((entry) => entry.action)),
    );
    const visible = entries.data.filter(
        (entry) => action === ANY || entry.action === action,
    );
    const selected =
        entries.data.find((entry) => entry.id === selectedId) ?? visible[0];
    const exportUrl = exportCsv({ query: activeFilters(filters) }).url;

    function apply(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const data = new FormData(event.currentTarget);
        const text = (name: string) => {
            const value = data.get(name);

            return typeof value === 'string' ? value.trim() : '';
        };
        const query: Record<string, string | number> = { ...base, page: 1 };

        for (const [name, value] of [
            ['search', text('search')],
            ['user_id', userId === ANY ? '' : userId],
            ['module', module === ANY ? '' : module],
            ['from', text('from')],
            ['to', text('to')],
        ]) {
            if (value) {
                query[name] = value;
            }
        }

        router.get(index({ query }).url, {}, { preserveScroll: true });
    }

    function reset() {
        setUserId(ANY);
        setModule(ANY);
        router.get(index({ query: base }).url, {}, { preserveScroll: true });
    }

    return (
        <AppLayout
            title="Activity log"
            breadcrumbs={[{ label: 'Settings' }, { label: 'Activity log' }]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <div className="flex items-center gap-2">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Activity log
                        </h1>
                        <StatusBadge tone="muted">Read-only</StatusBadge>
                    </div>
                    <p className="text-sm text-muted-foreground">
                        Every change, stamped with user and time. Entries cannot
                        be edited or deleted.
                    </p>
                </div>
                <Button asChild variant="outline" size="sm">
                    <a href={exportUrl}>
                        <svg
                            aria-hidden="true"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="2"
                        >
                            <path d="M12 4v12M7 11l5 5 5-5M4 20h16" />
                        </svg>
                        Export CSV
                    </a>
                </Button>
            </div>

            <form
                onSubmit={apply}
                role="search"
                className="grid grid-cols-[repeat(auto-fit,minmax(170px,1fr))] items-end gap-3"
            >
                <div className="col-span-full grid gap-2 sm:col-span-2">
                    <Label htmlFor="activity-search">
                        Search record, document no. or user
                    </Label>
                    <Input
                        key={filters.search ?? ''}
                        id="activity-search"
                        name="search"
                        type="search"
                        maxLength={254}
                        defaultValue={filters.search ?? ''}
                        placeholder="Search record, document no. or user…"
                        className="h-10"
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="activity-user">User</Label>
                    <Select value={userId} onValueChange={setUserId}>
                        <SelectTrigger
                            id="activity-user"
                            className="w-full data-[size=default]:h-10"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent position="popper">
                            <SelectItem value={ANY}>All users</SelectItem>
                            {users.map((user) => (
                                <SelectItem
                                    key={user.id}
                                    value={String(user.id)}
                                >
                                    {user.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="activity-module">Module</Label>
                    <Select value={module} onValueChange={setModule}>
                        <SelectTrigger
                            id="activity-module"
                            className="w-full data-[size=default]:h-10"
                        >
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent position="popper">
                            <SelectItem value={ANY}>All modules</SelectItem>
                            {modules.map((item) => (
                                <SelectItem key={item.value} value={item.value}>
                                    {item.label}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="activity-from">From</Label>
                    <Input
                        key={'from-' + (filters.from ?? '')}
                        id="activity-from"
                        name="from"
                        type="date"
                        defaultValue={filters.from ?? ''}
                        className="h-10"
                    />
                </div>
                <div className="grid gap-2">
                    <Label htmlFor="activity-to">To</Label>
                    <Input
                        key={'to-' + (filters.to ?? '')}
                        id="activity-to"
                        name="to"
                        type="date"
                        defaultValue={filters.to ?? ''}
                        className="h-10"
                    />
                </div>
                <div className="flex gap-2">
                    <Button type="submit" size="sm" className="h-10">
                        Apply
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        className="h-10"
                        onClick={reset}
                    >
                        Reset
                    </Button>
                </div>
            </form>

            {actions.length > 0 && (
                <div
                    role="group"
                    aria-label="Filter this page by action"
                    className="flex flex-wrap gap-2"
                >
                    {[ANY, ...actions].map((item) => (
                        <Button
                            key={item}
                            type="button"
                            size="sm"
                            variant={action === item ? 'default' : 'outline'}
                            aria-pressed={action === item}
                            onClick={() => setAction(item)}
                        >
                            {item === ANY ? 'All' : titleCase(item)}
                        </Button>
                    ))}
                </div>
            )}

            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">When</TableHead>
                            <TableHead scope="col">User</TableHead>
                            <TableHead scope="col">Action</TableHead>
                            <TableHead scope="col">Record</TableHead>
                            <TableHead scope="col">What changed</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {visible.map((entry) => (
                            <TableRow
                                key={entry.id}
                                data-state={
                                    entry.id === selected?.id
                                        ? 'selected'
                                        : undefined
                                }
                            >
                                <TableCell className="whitespace-nowrap">
                                    {dateTime.format(
                                        new Date(entry.created_at),
                                    )}
                                </TableCell>
                                <TableCell>
                                    <div className="grid">
                                        <span>
                                            {entry.user?.name ?? 'System'}
                                        </span>
                                        {entry.user?.role && (
                                            <span className="text-xs text-muted-foreground">
                                                {entry.user.role}
                                            </span>
                                        )}
                                    </div>
                                </TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={
                                            actionTones[entry.action] ?? 'draft'
                                        }
                                    >
                                        {titleCase(entry.action)}
                                    </StatusBadge>
                                </TableCell>
                                <TableCell>
                                    <Button
                                        type="button"
                                        variant="link"
                                        size="sm"
                                        className="h-auto p-0"
                                        aria-pressed={entry.id === selected?.id}
                                        onClick={() => setSelectedId(entry.id)}
                                    >
                                        {entry.subject?.label ?? entry.event}
                                    </Button>
                                </TableCell>
                                <TableCell className="whitespace-normal text-muted-foreground">
                                    {entry.description}
                                </TableCell>
                            </TableRow>
                        ))}
                        {visible.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={5}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No activity matches these filters.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>

            <div className="flex flex-wrap items-center justify-between gap-3">
                <p role="status" className="text-sm text-muted-foreground">
                    {entries.total === 0
                        ? '0 entries'
                        : 'Showing ' +
                          entries.from +
                          '–' +
                          entries.to +
                          ' of ' +
                          entries.total.toLocaleString('en-US') +
                          (entries.total === 1 ? ' entry' : ' entries')}
                </p>
                <div className="flex flex-wrap items-center gap-3">
                    <div className="flex items-center gap-2">
                        <Label
                            htmlFor="activity-rows"
                            className="text-muted-foreground"
                        >
                            Rows per page
                        </Label>
                        <Select
                            value={String(filters.per_page)}
                            onValueChange={(value) =>
                                router.get(
                                    index({
                                        query: {
                                            ...activeFilters(filters),
                                            per_page: Number(value),
                                            page: 1,
                                        },
                                    }).url,
                                    {},
                                    { preserveScroll: true },
                                )
                            }
                        >
                            <SelectTrigger id="activity-rows" size="sm">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent position="popper">
                                {pageSizes.map((size) => (
                                    <SelectItem key={size} value={String(size)}>
                                        {size}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>
                    <PageLinks entries={entries} filters={filters} />
                </div>
            </div>

            {selected && <DetailCard entry={selected} />}
        </AppLayout>
    );
}

function DetailCard({ entry }: { entry: Entry }) {
    const title = entry.subject?.label ?? entry.event;

    return (
        <section
            aria-labelledby="activity-detail"
            className="grid gap-3 rounded-lg border border-border p-4"
        >
            <div className="grid gap-1">
                <h2 id="activity-detail" className="text-[15px] font-semibold">
                    Before and after · {title}
                </h2>
                <p className="text-xs text-muted-foreground">
                    {titleCase(entry.action)} by {entry.user?.name ?? 'System'}
                    {entry.ip_address ? ' from ' + entry.ip_address : ''},{' '}
                    {dateTimeSeconds.format(new Date(entry.created_at))}
                </p>
            </div>
            {entry.changes.length === 0 ? (
                <p className="text-sm text-muted-foreground">
                    No field-level changes were recorded for this entry.
                </p>
            ) : (
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Field</TableHead>
                                <TableHead scope="col">Before</TableHead>
                                <TableHead scope="col">After</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {entry.changes.map((change) => (
                                <TableRow key={change.field}>
                                    <TableCell>
                                        <code className="font-mono text-xs">
                                            {change.field}
                                        </code>
                                    </TableCell>
                                    <TableCell className="wrap-anywhere whitespace-normal text-muted-foreground">
                                        {display(change.before)}
                                    </TableCell>
                                    <TableCell className="font-medium wrap-anywhere whitespace-normal">
                                        {display(change.after)}
                                    </TableCell>
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            )}
        </section>
    );
}

function PageLinks({
    entries,
    filters,
}: {
    entries: EntryPage;
    filters: Filters;
}) {
    const { current_page: current, last_page: last } = entries;

    if (last === 1) {
        return null;
    }

    const pages = Array.from(
        new Set([1, current - 1, current, current + 1, last]),
    )
        .filter((page) => page >= 1 && page <= last)
        .sort((first, second) => first - second);

    function pageLink(page: number) {
        return index({
            query: {
                ...activeFilters(filters),
                per_page: filters.per_page,
                page,
            },
        });
    }

    return (
        <Pagination className="w-auto" aria-label="Activity pagination">
            <PaginationContent>
                <PaginationItem>
                    {current > 1 ? (
                        <PaginationLink asChild size="sm">
                            <Link href={pageLink(current - 1)} preserveScroll>
                                Previous
                            </Link>
                        </PaginationLink>
                    ) : (
                        <Button size="sm" variant="ghost" disabled>
                            Previous
                        </Button>
                    )}
                </PaginationItem>
                {pages.map((page, position) => (
                    <PaginationItem
                        key={page}
                        className="hidden items-center sm:flex"
                    >
                        {position > 0 && page - pages[position - 1] > 1 && (
                            <PaginationEllipsis />
                        )}
                        <PaginationLink
                            isActive={page === current}
                            asChild
                            size="icon-sm"
                        >
                            <Link
                                href={pageLink(page)}
                                preserveScroll
                                aria-label={'Page ' + page}
                            >
                                {page}
                            </Link>
                        </PaginationLink>
                    </PaginationItem>
                ))}
                <PaginationItem>
                    {current < last ? (
                        <PaginationLink asChild size="sm">
                            <Link href={pageLink(current + 1)} preserveScroll>
                                Next
                            </Link>
                        </PaginationLink>
                    ) : (
                        <Button size="sm" variant="ghost" disabled>
                            Next
                        </Button>
                    )}
                </PaginationItem>
            </PaginationContent>
        </Pagination>
    );
}
