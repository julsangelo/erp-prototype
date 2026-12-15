import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import {
    cleanQuery,
    ConfirmButton,
    numCell,
    PageHeader,
    PageNav,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import type { StatusTone } from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { money } from '@/lib/inventory-format';
import { exportCsv, index, postToGl } from '@/routes/accounting/journals';
import { download } from '@/routes/accounting/journals/batches';
import type { Paginator } from '@/types/inventory';

type Status = '' | 'pending' | 'posted' | 'exported';

type Account = { code: string; name: string };

type Entry = {
    id: number;
    key: string;
    kind: 'inventory' | 'purchasing';
    kind_label: string;
    selectable: boolean;
    date: string;
    source: { label: string; href: string | null };
    debit: Account;
    credit: Account;
    amount: string | null;
    memo: string | null;
    status: Exclude<Status, ''>;
    status_label: string;
};

type Filters = {
    status: Status;
    from: string;
    to: string;
    search: string;
    source: '' | 'inventory' | 'purchasing';
    per_page: number;
    page: number;
};

type Batch = {
    id: number;
    number: string;
    exported_at: string;
    exported_by: string;
    entry_count: number;
    total: string;
};

const statusTones: Record<Entry['status'], StatusTone> = {
    pending: 'warning',
    posted: 'success',
    exported: 'info',
};

const NOT_IN_CHART = 'Not in chart';
const ALL_SOURCES = 'all';

function AccountCell({ account }: { account: Account }) {
    return (
        <span>
            <span className="font-mono text-xs">{account.code}</span>{' '}
            <span
                className={
                    account.name === NOT_IN_CHART
                        ? 'text-amber-700 italic dark:text-amber-300'
                        : 'text-muted-foreground'
                }
            >
                {account.name}
            </span>
        </span>
    );
}

export default function JournalEntries({
    filters,
    statusCounts,
    entries,
    totals,
    gl,
    handOverPending,
    exportPending,
    sources,
    batches,
    can,
}: {
    filters: Filters;
    statusCounts: Record<'all' | 'pending' | 'posted' | 'exported', number>;
    entries: Paginator<Entry>;
    totals:
        | { code: string; name: string; debit: string; credit: string }[]
        | null;
    gl: { enabled: boolean };
    handOverPending: number;
    exportPending: number;
    sources: { value: 'inventory' | 'purchasing'; label: string }[];
    batches: Batch[];
    can: { post: boolean; export: boolean };
}) {
    const { flash, props } = usePage();
    const errors = (props.errors ?? {}) as Record<string, string>;
    const [selected, setSelected] = useState<string[]>([]);
    const [search, setSearch] = useState(filters.search);

    useEffect(() => {
        if (flash.download) {
            window.location.href = flash.download;
        }
    }, [flash.download]);

    const query = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };

        return cleanQuery({
            status: next.status,
            from: next.from,
            to: next.to,
            search: next.search,
            source: next.source,
            per_page: next.per_page !== 20 ? next.per_page : null,
            page: next.page > 1 ? next.page : null,
        });
    };
    const go = (patch: Partial<Filters>) => {
        setSelected([]);
        router.get(index({ query: query({ ...patch, page: 1 }) }).url);
    };
    const criteria = {
        status: filters.status,
        from: filters.from,
        to: filters.to,
        search: filters.search,
        source: filters.source,
    };
    const pendingOnPage = entries.data.filter(
        (entry) => entry.selectable && entry.status === 'pending',
    );
    const handOverCount = selected.length || handOverPending;
    const exportCount = selected.length
        ? selected.filter((key) => key.startsWith('inventory-')).length
        : exportPending;
    const handOver = (target: typeof postToGl | typeof exportCsv) => {
        const inventoryIds = selected
            .filter((key) => key.startsWith('inventory-'))
            .map((key) => Number(key.slice('inventory-'.length)));
        const purchaseIds = selected
            .filter((key) => key.startsWith('purchasing-'))
            .map((key) => Number(key.slice('purchasing-'.length)));
        router.post(
            target(),
            target === postToGl
                ? { ...criteria, ids: inventoryIds, purchase_ids: purchaseIds }
                : { ...criteria, ids: inventoryIds },
            { preserveScroll: true, onSuccess: () => setSelected([]) },
        );
    };
    const toggle = (key: string) =>
        setSelected((current) =>
            current.includes(key)
                ? current.filter((value) => value !== key)
                : [...current, key],
        );
    const allSelected =
        pendingOnPage.length > 0 &&
        pendingOnPage.every((entry) => selected.includes(entry.key));
    const period =
        filters.from || filters.to
            ? (filters.from || '…') + ' – ' + (filters.to || '…')
            : 'all dates';

    return (
        <AppLayout
            title="Journal entries"
            breadcrumbs={[{ label: 'Reports' }, { label: 'Journal entries' }]}
        >
            <PageHeader
                title="Journal entries"
                subtitle="Debits and credits from inventory and purchasing postings, named from the chart of accounts."
                actions={
                    can.post && (
                        <>
                            {can.export && (
                                <ConfirmButton
                                    variant="outline"
                                    label="Export CSV"
                                    disabled={exportCount === 0}
                                    title={`Export ${exportCount} pending inventory entries?`}
                                    description="Exported entries are locked: they can no longer be posted to the GL or exported again. You can download the batch again later."
                                    onConfirm={() => handOver(exportCsv)}
                                />
                            )}
                            {gl.enabled && (
                                <ConfirmButton
                                    label={`Post ${handOverCount} to GL`}
                                    disabled={handOverCount === 0}
                                    title={`Post ${handOverCount} entries to the general ledger?`}
                                    description="Pending entries are grouped into one balanced journal per source document and marked posted. This cannot be undone."
                                    onConfirm={() => handOver(postToGl)}
                                />
                            )}
                        </>
                    )
                }
            />
            {can.post && !gl.enabled && (
                <p className="text-sm text-muted-foreground">
                    The ledger is set to external accounting software in
                    Accounting settings, so entries are exported as CSV instead
                    of posted to the GL.
                </p>
            )}
            {errors.journals && (
                <p role="alert" className="text-sm text-destructive">
                    {errors.journals}
                </p>
            )}
            <TabBar<Status>
                label="Journal status"
                value={filters.status}
                onChange={(status) => go({ status })}
                tabs={[
                    { key: '', label: 'All', count: statusCounts.all },
                    {
                        key: 'pending',
                        label: 'Pending',
                        count: statusCounts.pending,
                    },
                    {
                        key: 'posted',
                        label: 'Posted',
                        count: statusCounts.posted,
                    },
                    {
                        key: 'exported',
                        label: 'Exported',
                        count: statusCounts.exported,
                    },
                ]}
            />
            <form
                className="flex flex-wrap items-end gap-3"
                onSubmit={(event) => {
                    event.preventDefault();
                    go({ search });
                }}
            >
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    Search
                    <Input
                        className="h-9 w-64"
                        value={search}
                        placeholder="Document, account or memo"
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </label>
                <div className="grid gap-1.5 text-xs text-muted-foreground">
                    <span id="journal-source-label">Source</span>
                    <SelectBox
                        label="Source"
                        className="h-9 w-40"
                        value={filters.source || ALL_SOURCES}
                        onChange={(value) =>
                            go({
                                source:
                                    value === ALL_SOURCES
                                        ? ''
                                        : (value as Filters['source']),
                            })
                        }
                        options={
                            sources.length > 1
                                ? [
                                      {
                                          value: ALL_SOURCES,
                                          label: 'All sources',
                                      },
                                      ...sources,
                                  ]
                                : sources
                        }
                    />
                </div>
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    From
                    <Input
                        type="date"
                        className="h-9 w-40"
                        value={filters.from}
                        onChange={(event) => go({ from: event.target.value })}
                    />
                </label>
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    To
                    <Input
                        type="date"
                        className="h-9 w-40"
                        value={filters.to}
                        onChange={(event) => go({ to: event.target.value })}
                    />
                </label>
                <Button type="submit" size="sm" variant="outline">
                    Search
                </Button>
            </form>
            <div
                id={'panel-' + filters.status}
                role="tabpanel"
                className="min-w-0 rounded-md border border-border"
            >
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            {can.post && (
                                <TableHead scope="col" className="w-8">
                                    <input
                                        type="checkbox"
                                        aria-label="Select all pending entries on this page"
                                        checked={allSelected}
                                        disabled={pendingOnPage.length === 0}
                                        onChange={() =>
                                            setSelected(
                                                allSelected
                                                    ? []
                                                    : pendingOnPage.map(
                                                          (entry) => entry.key,
                                                      ),
                                            )
                                        }
                                    />
                                </TableHead>
                            )}
                            <TableHead scope="col">Date</TableHead>
                            <TableHead scope="col">Source</TableHead>
                            <TableHead scope="col">Debit</TableHead>
                            <TableHead scope="col">Credit</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Amount (₱)
                            </TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {entries.data.map((entry) => (
                            <TableRow key={entry.key}>
                                {can.post && (
                                    <TableCell>
                                        {entry.selectable &&
                                            entry.status === 'pending' && (
                                                <input
                                                    type="checkbox"
                                                    aria-label={
                                                        'Select entry ' +
                                                        entry.id
                                                    }
                                                    checked={selected.includes(
                                                        entry.key,
                                                    )}
                                                    onChange={() =>
                                                        toggle(entry.key)
                                                    }
                                                />
                                            )}
                                    </TableCell>
                                )}
                                <TableCell className="whitespace-nowrap">
                                    {entry.date}
                                </TableCell>
                                <TableCell
                                    className="font-mono text-xs"
                                    title={entry.memo ?? undefined}
                                >
                                    {entry.source.href ? (
                                        <Link
                                            href={entry.source.href}
                                            className="underline-offset-4 hover:underline"
                                        >
                                            {entry.source.label}
                                        </Link>
                                    ) : (
                                        entry.source.label
                                    )}
                                    <span className="block font-sans text-[11px] text-muted-foreground">
                                        {entry.kind_label}
                                    </span>
                                </TableCell>
                                <TableCell>
                                    <AccountCell account={entry.debit} />
                                </TableCell>
                                <TableCell>
                                    <AccountCell account={entry.credit} />
                                </TableCell>
                                <TableCell className={numCell}>
                                    {money(entry.amount)}
                                </TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={statusTones[entry.status]}
                                    >
                                        {entry.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {entries.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={can.post ? 7 : 6}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No journal entries match these filters.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            <PageNav
                data={entries}
                noun="entries"
                href={(page) => index({ query: query({ page }) }).url}
            />
            <div className="grid gap-5 lg:grid-cols-2">
                {totals && (
                    <section className="grid gap-3 rounded-md border border-border p-4">
                        <h2 className="text-sm font-semibold">
                            Totals by account · {period}
                        </h2>
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Account</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Debit (₱)
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Credit (₱)
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {totals.map((row) => (
                                    <TableRow key={row.code}>
                                        <TableCell>
                                            <AccountCell account={row} />
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.debit}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {row.credit}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {totals.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={3}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No entries.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </section>
                )}
                <section className="grid content-start gap-3 rounded-md border border-border p-4 text-sm">
                    <h2 className="font-semibold">How entries get to the GL</h2>
                    <p className="text-muted-foreground">
                        Posting a stock document writes entries here as Pending,
                        in the same transaction. With the built-in ledger, “Post
                        to GL” creates one journal per document and marks them
                        Posted; every account must be active in the chart of
                        accounts. With external software, export CSV; entries
                        become Exported and are locked. Nothing is edited. A
                        reversal document creates opposite entries. Purchasing
                        entries are listed here and handed over from their
                        documents.
                    </p>
                    {batches.length > 0 && (
                        <>
                            <h3 className="pt-2 font-semibold">
                                Export batches
                            </h3>
                            <ul className="grid gap-1">
                                {batches.map((batch) => (
                                    <li
                                        key={batch.id}
                                        className="flex flex-wrap items-center justify-between gap-2"
                                    >
                                        <span>
                                            <span className="font-mono text-xs">
                                                {batch.number}
                                            </span>{' '}
                                            <span className="text-muted-foreground">
                                                {batch.entry_count} entries · ₱
                                                {batch.total} ·{' '}
                                                {batch.exported_by} ·{' '}
                                                {batch.exported_at}
                                            </span>
                                        </span>
                                        <a
                                            href={download(batch.id).url}
                                            className="text-xs underline underline-offset-4"
                                        >
                                            Download again
                                        </a>
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
