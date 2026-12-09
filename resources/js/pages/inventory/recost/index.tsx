import { Link, router } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    cleanQuery,
    Kpi,
    numCell,
    PageHeader,
    PageNav,
    SelectBox,
    TabBar,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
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
import { money } from '@/lib/inventory-format';
import { useCan } from '@/lib/permissions';
import { recostStatusTones } from '@/lib/recost';
import { create, index, show } from '@/routes/accounting/recost';
import { edit as inventorySettings } from '@/routes/inventory/settings';
import type { Display, Option, Paginator } from '@/types/inventory';

type JobRow = {
    id: number;
    number: string;
    status: string;
    status_label: string;
    trigger: string;
    trigger_document: string | null;
    from_date: string;
    items: string;
    item_count: number;
    moves: number;
    value_difference: Display;
    maker: string;
    created: string | null;
    failure_message: string | null;
};

type Filters = { status: string; trigger: string; search: string };

export default function RecostJobsIndex({
    jobs,
    filters,
    statuses,
    triggers,
    counts,
    settingOn,
}: {
    jobs: Paginator<JobRow>;
    filters: Filters;
    statuses: Option[];
    triggers: Option[];
    counts: {
        preview: number;
        queued: number;
        failed: number;
        cancelled: number;
    };
    settingOn: boolean;
}) {
    const can = useCan();
    const canRun = can('inventory.recost.run');
    const failed = jobs.data.find((job) => job.status === 'failed');
    const go = (query: Partial<Filters>) =>
        router.get(
            index({ query: cleanQuery({ ...filters, ...query }) }).url,
            {},
            { preserveScroll: true },
        );

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const value = new FormData(event.currentTarget).get('search');
        go({ search: typeof value === 'string' ? value.trim() : '' });
    }

    return (
        <AppLayout
            title="Recost jobs"
            breadcrumbs={[{ label: 'Accounting' }, { label: 'Recost jobs' }]}
        >
            <PageHeader
                title="Recost jobs"
                subtitle="Fixes the cost of issues and sales dated after a back-dated posting. Frozen days get a catch-up entry on the first open day."
                actions={
                    canRun && (
                        <Button asChild size="sm">
                            <Link href={create().url}>New recost job</Link>
                        </Button>
                    )
                }
            />
            <p
                role="status"
                className="rounded-md border border-blue-200 bg-blue-50 px-4 py-3 text-sm text-blue-800 dark:border-blue-500/30 dark:bg-blue-500/10 dark:text-blue-300"
            >
                Preview only. Posting comes in a later release. Moving-average
                items only; standard-cost items use a standard cost change
                instead.
            </p>
            {!settingOn && (
                <p className="rounded-md border border-border bg-muted/40 px-4 py-3 text-sm">
                    Recost after back-dated postings is Off in Inventory
                    settings.{' '}
                    {can('inventory.settings.manage') && (
                        <Link
                            href={inventorySettings().url}
                            className="underline"
                        >
                            Open Inventory settings
                        </Link>
                    )}
                </p>
            )}
            <div className="grid grid-cols-[repeat(auto-fit,minmax(180px,1fr))] gap-3">
                <Kpi
                    label="In preview"
                    value={counts.preview}
                    note="ready to check"
                />
                <Kpi
                    label="Queued"
                    value={counts.queued}
                    note="preview not built yet"
                />
                <Kpi
                    label="Failed"
                    value={counts.failed}
                    note="needs a refreshed preview"
                    tone={counts.failed > 0 ? 'danger' : undefined}
                />
                <Kpi
                    label="Cancelled"
                    value={counts.cancelled}
                    note="kept in the log"
                />
            </div>
            <TabBar
                label="Status"
                value={filters.status || 'all'}
                tabs={[{ key: 'all', label: 'All statuses' }].concat(
                    statuses.map((s) => ({ key: s.value, label: s.label })),
                )}
                onChange={(key) => go({ status: key === 'all' ? '' : key })}
            />
            <form
                onSubmit={search}
                role="search"
                className="flex flex-wrap items-end gap-3"
            >
                <div className="grid min-w-60 flex-1 gap-1">
                    <Label htmlFor="recost-search" className="sr-only">
                        Search job no., item or document
                    </Label>
                    <Input
                        key={filters.search}
                        type="search"
                        id="recost-search"
                        name="search"
                        placeholder="Search job no., item or document"
                        defaultValue={filters.search}
                        className="h-10"
                    />
                </div>
                <div className="w-48">
                    <SelectBox
                        label="Trigger"
                        className="h-10"
                        value={filters.trigger || 'all'}
                        options={[
                            { value: 'all', label: 'All triggers' },
                            ...triggers,
                        ]}
                        onChange={(value) =>
                            go({ trigger: value === 'all' ? '' : value })
                        }
                    />
                </div>
                <Button type="submit" size="sm" variant="outline">
                    Search
                </Button>
            </form>
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Job</TableHead>
                            <TableHead scope="col">Items</TableHead>
                            <TableHead scope="col">From</TableHead>
                            <TableHead scope="col">Trigger · maker</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Moves
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Value diff. (₱)
                            </TableHead>
                            <TableHead scope="col">Created</TableHead>
                            <TableHead scope="col">Status</TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {jobs.data.map((job) => (
                            <TableRow key={job.id}>
                                <TableCell>
                                    <Link
                                        href={show(job.id).url}
                                        className="font-mono text-xs hover:underline"
                                    >
                                        {job.number}
                                    </Link>
                                </TableCell>
                                <TableCell>{job.items}</TableCell>
                                <TableCell>{job.from_date}</TableCell>
                                <TableCell>
                                    {job.trigger}
                                    {job.trigger_document && (
                                        <span className="ml-1 font-mono text-xs">
                                            {job.trigger_document}
                                        </span>
                                    )}{' '}
                                    · {job.maker}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {job.status === 'preview' ? job.moves : '—'}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {job.status === 'preview'
                                        ? money(job.value_difference)
                                        : '—'}
                                </TableCell>
                                <TableCell className="text-xs">
                                    {job.created ?? '—'}
                                </TableCell>
                                <TableCell>
                                    <StatusBadge
                                        tone={
                                            recostStatusTones[job.status] ??
                                            'muted'
                                        }
                                    >
                                        {job.status_label}
                                    </StatusBadge>
                                </TableCell>
                            </TableRow>
                        ))}
                        {jobs.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={8}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    {filters.status ||
                                    filters.trigger ||
                                    filters.search
                                        ? 'No recost jobs match these filters.'
                                        : 'No recost jobs. Jobs appear here when a back-dated posting changes the cost of later issues or sales.'}
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
            </div>
            {failed?.failure_message && (
                <p className="text-sm text-destructive">
                    {failed.number} failed: “{failed.failure_message}”
                </p>
            )}
            <PageNav
                data={jobs}
                noun="jobs"
                href={(page) =>
                    index({
                        query: cleanQuery({ ...filters, page }),
                    }).url
                }
            />
        </AppLayout>
    );
}
