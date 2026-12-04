import { Link, router } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { Badge } from '@/components/ui/badge';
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
import { create, index, show } from '@/routes/users';
import { formatJoinedDate, roleLabels, statusLabels } from './directory';
import type { DirectoryFilters, UserDetails } from './directory';
import UsersLayout from './layout';

type UserPage = {
    data: UserDetails[];
    total: number;
    from: number | null;
    to: number | null;
    current_page: number;
    last_page: number;
};

export default function UsersIndex({
    users,
    filters,
    pageSizes,
}: {
    users: UserPage;
    filters: DirectoryFilters;
    pageSizes: number[];
}) {
    function search(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        const input = new FormData(event.currentTarget).get('search');
        const searchValue = typeof input === 'string' ? input.trim() : '';

        router.get(
            index({ query: { ...filters, search: searchValue, page: 1 } }).url,
            {},
            {
                preserveScroll: true,
            },
        );
    }

    return (
        <UsersLayout title="Users" filters={filters}>
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        Users
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        View and manage accounts and access in your workspace.
                    </p>
                </div>
                <Button asChild size="sm">
                    <Link href={create({ query: filters })}>Create user</Link>
                </Button>
            </div>

            <section aria-label="Users directory" className="grid gap-3">
                <form
                    onSubmit={search}
                    role="search"
                    className="relative w-full"
                >
                    <Label htmlFor="user-search" className="sr-only">
                        Search users
                    </Label>
                    <Input
                        key={filters.search}
                        type="search"
                        id="user-search"
                        name="search"
                        placeholder="Search by name or email…"
                        defaultValue={filters.search}
                        maxLength={254}
                        className="h-10 w-full pr-12"
                    />
                    <Button
                        type="submit"
                        variant="ghost"
                        size="icon-sm"
                        aria-label="Search"
                        className="absolute inset-y-0 right-1 my-auto text-muted-foreground"
                    >
                        <svg
                            aria-hidden="true"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="2"
                            strokeLinecap="round"
                        >
                            <circle cx="11" cy="11" r="7" />
                            <path d="m20 20-4-4" />
                        </svg>
                    </Button>
                </form>

                <div className="min-w-0 rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Name</TableHead>
                                <TableHead scope="col">Email</TableHead>
                                <TableHead scope="col">Role</TableHead>
                                <TableHead scope="col">Status</TableHead>
                                <TableHead scope="col">Joined</TableHead>
                                <TableHead scope="col">Actions</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {users.data.map((user) => (
                                <TableRow key={user.id}>
                                    <TableCell className="font-medium">
                                        {user.name}
                                    </TableCell>
                                    <TableCell className="text-muted-foreground">
                                        {user.email}
                                    </TableCell>
                                    <TableCell>
                                        {roleLabels[user.role]}
                                    </TableCell>
                                    <TableCell>
                                        <Badge
                                            variant={
                                                user.status === 'active'
                                                    ? 'secondary'
                                                    : 'outline'
                                            }
                                        >
                                            {statusLabels[user.status]}
                                        </Badge>
                                    </TableCell>
                                    <TableCell>
                                        {formatJoinedDate(user.created_at)}
                                    </TableCell>
                                    <TableCell>
                                        <Button
                                            asChild
                                            variant="ghost"
                                            size="sm"
                                        >
                                            <Link
                                                href={show(user.id, {
                                                    query: filters,
                                                })}
                                                aria-label={'View ' + user.name}
                                            >
                                                View
                                            </Link>
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {users.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={6}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        {filters.search
                                            ? 'No users match your search.'
                                            : 'No users yet.'}
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </div>

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p role="status" className="text-sm text-muted-foreground">
                        {users.total === 0
                            ? '0 users'
                            : 'Showing ' +
                              users.from +
                              '–' +
                              users.to +
                              ' of ' +
                              users.total +
                              (users.total === 1 ? ' user' : ' users')}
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
                                onValueChange={(value) => {
                                    router.get(
                                        index({
                                            query: {
                                                ...filters,
                                                per_page: Number(value),
                                                page: 1,
                                            },
                                        }).url,
                                        {},
                                        {
                                            preserveScroll: true,
                                        },
                                    );
                                }}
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
                        <PageLinks users={users} filters={filters} />
                    </div>
                </div>
            </section>
        </UsersLayout>
    );
}

function PageLinks({
    users,
    filters,
}: {
    users: UserPage;
    filters: DirectoryFilters;
}) {
    const { current_page: current, last_page: last } = users;

    if (last === 1) {
        return null;
    }

    const pages = Array.from(
        new Set([1, current - 1, current, current + 1, last]),
    )
        .filter((page) => page >= 1 && page <= last)
        .sort((first, second) => first - second);

    function pageLink(page: number) {
        return index({ query: { ...filters, page } });
    }

    return (
        <Pagination className="w-auto" aria-label="Users pagination">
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
