import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { SubmitEvent } from 'react';
import FamilyForm from '@/components/inventory/family-form';
import { PageHeader, PageNav } from '@/components/inventory/shared';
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
import { index, show, store } from '@/routes/inventory/families';
import { index as items } from '@/routes/inventory/items';
import type { FamilyOptions, FamilyRow, Paginator } from '@/types/inventory';

type Filters = { search: string; per_page: number; page: number };

export default function FamiliesIndex({
    filters,
    families,
    options,
    can,
}: {
    filters: Filters;
    families: Paginator<FamilyRow>;
    options: FamilyOptions;
    pageSizes: number[];
    can: { manage: boolean };
}) {
    const [creating, setCreating] = useState(false);
    const link = (query: Partial<Filters>) =>
        index({ query: { ...filters, ...query } }).url;

    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const input = new FormData(event.currentTarget).get('search');

        router.get(
            link({
                search: typeof input === 'string' ? input.trim() : '',
                page: 1,
            }),
            {},
            { preserveScroll: true },
        );
    }

    return (
        <AppLayout
            title="Item families"
            breadcrumbs={[
                { label: 'Inventory' },
                { label: 'Items', href: items().url },
                { label: 'Families' },
            ]}
        >
            <PageHeader
                title="Item families"
                subtitle="Products that differ by attributes such as size or pack. Each variant is a full item."
                actions={
                    <>
                        <Button asChild variant="outline" size="sm">
                            <Link href={items().url}>Back to items</Link>
                        </Button>
                        {can.manage && (
                            <Button size="sm" onClick={() => setCreating(true)}>
                                New family
                            </Button>
                        )}
                    </>
                }
            />

            {creating && can.manage && (
                <section
                    aria-label="New family"
                    className="grid gap-3 rounded-md border border-border p-4"
                >
                    <h2 className="text-base font-semibold">New family</h2>
                    <FamilyForm
                        family={null}
                        options={options}
                        action={store}
                        submitLabel="Create family"
                    />
                </section>
            )}

            <section aria-label="Families list" className="grid gap-3">
                <form onSubmit={search} role="search" className="w-full">
                    <Label htmlFor="family-search" className="sr-only">
                        Search families
                    </Label>
                    <Input
                        key={filters.search}
                        type="search"
                        id="family-search"
                        name="search"
                        placeholder="Search by code or name…"
                        defaultValue={filters.search}
                        maxLength={254}
                        className="h-10 w-full"
                    />
                </form>
                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Code</TableHead>
                                <TableHead scope="col">Name</TableHead>
                                <TableHead scope="col">Category</TableHead>
                                <TableHead scope="col">Attributes</TableHead>
                                <TableHead scope="col">Variants</TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {families.data.map((family) => (
                                <TableRow key={family.id}>
                                    <TableCell className="font-mono text-xs">
                                        {family.code}
                                    </TableCell>
                                    <TableCell className="font-medium">
                                        <Link
                                            href={show(family.id).url}
                                            className="hover:underline"
                                        >
                                            {family.name}
                                        </Link>
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {family.category ?? '—'}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {family.attributes.join(', ') || '—'}
                                    </TableCell>
                                    <TableCell className="tabular-nums">
                                        {family.variants_count}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                family.status === 'active'
                                                    ? 'success'
                                                    : 'muted'
                                            }
                                        >
                                            {family.status === 'active'
                                                ? 'Active'
                                                : 'Archived'}
                                        </StatusBadge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {families.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search
                                            ? 'No families match your search.'
                                            : 'No families yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>
                <PageNav
                    data={families}
                    noun="families"
                    href={(page) => link({ page })}
                />
            </section>
        </AppLayout>
    );
}
