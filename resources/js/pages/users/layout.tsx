import { Head, Link, usePage } from '@inertiajs/react';
import type { ReactNode } from 'react';
import AppearanceToggle from '@/components/appearance-toggle';
import { Button } from '@/components/ui/button';
import { index } from '@/routes/users';
import type { DirectoryFilters } from './directory';

export default function UsersLayout({
    title,
    filters,
    children,
}: {
    title: string;
    filters: DirectoryFilters;
    children: ReactNode;
}) {
    const { flash } = usePage();
    const directory = index({ query: filters });

    return (
        <div className="min-h-dvh bg-background text-foreground md:grid md:grid-cols-[16rem_minmax(0,1fr)]">
            <Head title={title === 'Users' ? title : title + ' · Users'} />
            <aside className="flex flex-col gap-5 border-b border-border bg-muted/35 px-4 py-4 md:border-r md:border-b-0">
                <div className="flex items-center gap-2.5">
                    <div className="grid size-8 place-items-center rounded-lg bg-primary text-primary-foreground">
                        <svg
                            aria-hidden="true"
                            viewBox="0 0 24 24"
                            fill="none"
                            stroke="currentColor"
                            strokeWidth="1.5"
                            className="size-4"
                        >
                            <path d="M12 3 3 8l9 5 9-5-9-5ZM3 12l9 5 9-5M3 16l9 5 9-5" />
                        </svg>
                    </div>
                    <div className="text-sm leading-tight">
                        <p className="font-semibold">Workspace</p>
                        <p className="text-xs text-muted-foreground">
                            Administration
                        </p>
                    </div>
                </div>
                <nav aria-label="Management" className="grid gap-1.5">
                    <p className="px-2 text-xs text-muted-foreground">
                        Management
                    </p>
                    <Button
                        asChild
                        variant="secondary"
                        size="sm"
                        className="justify-start"
                    >
                        <Link
                            href={directory}
                            aria-current={
                                title === 'Users' ? 'page' : undefined
                            }
                        >
                            <svg
                                aria-hidden="true"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                strokeWidth="1.5"
                            >
                                <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-4m-3-12a4 4 0 0 1 0 8" />
                                <circle cx="9" cy="7" r="4" />
                            </svg>
                            Users
                        </Link>
                    </Button>
                </nav>
                <p className="mt-auto hidden border-t border-border px-2 pt-3 text-xs text-muted-foreground md:block">
                    User administration
                </p>
            </aside>
            <div className="min-w-0">
                <header className="flex min-h-14 items-center justify-between gap-3 border-b border-border px-4 sm:px-8">
                    <nav
                        aria-label="Breadcrumb"
                        className="flex min-w-0 items-center gap-2 text-sm"
                    >
                        {title === 'Users' ? (
                            <span aria-current="page">Users</span>
                        ) : (
                            <>
                                <Link
                                    href={directory}
                                    className="text-muted-foreground hover:underline"
                                >
                                    Users
                                </Link>
                                <span
                                    aria-hidden="true"
                                    className="text-muted-foreground"
                                >
                                    ›
                                </span>
                                <span aria-current="page" className="truncate">
                                    {title}
                                </span>
                            </>
                        )}
                    </nav>
                    <AppearanceToggle />
                </header>
                <main className="grid w-full min-w-0 gap-6 px-4 py-7 sm:px-8 sm:py-8">
                    {flash.message && (
                        <p
                            role="status"
                            className="rounded-md border bg-muted px-4 py-3 text-sm"
                        >
                            {flash.message}
                        </p>
                    )}
                    {children}
                </main>
            </div>
        </div>
    );
}
