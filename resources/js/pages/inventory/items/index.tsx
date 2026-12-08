import { Link, router } from '@inertiajs/react';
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
import { qty } from '@/lib/inventory-format';
import { useCan, useFeature } from '@/lib/permissions';
import {
    index as families,
    show as showFamily,
} from '@/routes/inventory/families';
import { create, index, show } from '@/routes/inventory/items';
import type { ItemFilters, ItemRow, Paginator } from '@/types/inventory';

export default function ItemsIndex({
    filters,
    classCounts,
    items,
    pageSizes,
}: {
    filters: ItemFilters;
    classCounts: { value: string; label: string; count: number }[];
    items: Paginator<ItemRow>;
    pageSizes: number[];
}) {
    const can = useCan();
    const hasFeature = useFeature();
    const link = (query: Partial<ItemFilters>) =>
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
            title="Items"
            breadcrumbs={[{ label: 'Inventory' }, { label: 'Items' }]}
        >
            <PageHeader
                title="Items"
                subtitle="Everything you buy, make, store or sell."
                actions={
                    <>
                        {hasFeature('variants') && (
                            <Button asChild variant="outline" size="sm">
                                <Link href={families().url}>Families</Link>
                            </Button>
                        )}
                        {can('inventory.items.manage') && (
                            <Button asChild size="sm">
                                <Link href={create().url}>New item</Link>
                            </Button>
                        )}
                    </>
                }
            />

            <section aria-label="Items list" className="grid gap-3">
                <TabBar
                    label="Item class"
                    value={filters.class || 'all'}
                    tabs={classCounts.map((tab) => ({
                        key: tab.value === '' ? 'all' : tab.value,
                        label: tab.label,
                        count: tab.count,
                    }))}
                    onChange={(value) =>
                        router.get(
                            link({
                                class: value === 'all' ? '' : value,
                                page: 1,
                            }),
                            {},
                            { preserveScroll: true },
                        )
                    }
                />
                <form onSubmit={search} role="search" className="w-full">
                    <Label htmlFor="item-search" className="sr-only">
                        Search items
                    </Label>
                    <Input
                        key={filters.search}
                        type="search"
                        id="item-search"
                        name="search"
                        placeholder="Search by SKU, name or barcode…"
                        defaultValue={filters.search}
                        maxLength={254}
                        className="h-10 w-full"
                    />
                </form>

                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">SKU</TableHead>
                                <TableHead scope="col">Name</TableHead>
                                <TableHead scope="col">Category</TableHead>
                                <TableHead scope="col">Class</TableHead>
                                <TableHead scope="col">Tracking</TableHead>
                                <TableHead scope="col">Costing</TableHead>
                                <TableHead scope="col" className={numCell}>
                                    On hand
                                </TableHead>
                                <TableHead scope="col" className={numCell}>
                                    Available
                                </TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {items.data.map((item) => (
                                <TableRow key={item.id}>
                                    <TableCell className="font-mono text-xs">
                                        {item.sku}
                                    </TableCell>
                                    <TableCell className="font-medium">
                                        <Link
                                            href={show(item.id).url}
                                            className="hover:underline"
                                        >
                                            {item.name}
                                        </Link>
                                        {item.family && (
                                            <span className="block text-xs font-normal text-muted-foreground">
                                                <Link
                                                    href={
                                                        showFamily(
                                                            item.family.id,
                                                        ).url
                                                    }
                                                    className="hover:underline"
                                                >
                                                    {item.family.name}
                                                </Link>
                                                {item.variant_label &&
                                                    ' · ' + item.variant_label}
                                            </span>
                                        )}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {item.category ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        {item.item_class_label}
                                    </TableCell>
                                    <TableCell>{item.tracking_label}</TableCell>
                                    <TableCell>{item.costing_label}</TableCell>
                                    <TableCell className={numCell}>
                                        {qty(item.on_hand)} {item.base_uom}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {qty(item.available)} {item.base_uom}
                                    </TableCell>
                                    <TableCell>
                                        <StatusBadge
                                            tone={
                                                item.status === 'active'
                                                    ? 'success'
                                                    : 'muted'
                                            }
                                        >
                                            {item.status === 'active'
                                                ? 'Active'
                                                : 'Archived'}
                                        </StatusBadge>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {items.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={9}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search
                                            ? 'No items match your search.'
                                            : 'No items yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>

                <div className="grid gap-3">
                    <PageNav
                        data={items}
                        noun="items"
                        href={(page) => link({ page })}
                    />
                    <div className="flex items-center justify-end gap-2">
                        <Label
                            htmlFor="rows-per-page"
                            className="text-muted-foreground"
                        >
                            Rows per page
                        </Label>
                        <div className="w-20">
                            <SelectBox
                                id="rows-per-page"
                                size="sm"
                                value={String(filters.per_page)}
                                options={pageSizes.map((size) => ({
                                    value: String(size),
                                    label: String(size),
                                }))}
                                onChange={(value) =>
                                    router.get(
                                        link({
                                            per_page: Number(value),
                                            page: 1,
                                        }),
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            />
                        </div>
                    </div>
                </div>
            </section>
        </AppLayout>
    );
}
