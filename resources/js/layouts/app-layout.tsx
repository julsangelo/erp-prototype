import { Head, Link, usePage } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import type { ReactNode } from 'react';
import AppearanceToggle from '@/components/appearance-toggle';
import { Button } from '@/components/ui/button';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { navGroups, navIconPaths, navItems } from '@/lib/navigation';
import type { NavGroup, NavItem } from '@/lib/navigation';
import { useCan, useFeature } from '@/lib/permissions';
import { index as positionsIndex } from '@/routes/hr/positions';

export type Breadcrumb = { label: string; href?: string };

function isActive(item: NavItem, currentUrl: string) {
    const current = new URL(currentUrl, 'http://localhost');
    const target = new URL(item.href(), 'http://localhost');
    const matchesPath =
        current.pathname === target.pathname ||
        current.pathname.startsWith(target.pathname + '/');

    return (
        matchesPath &&
        [...target.searchParams].every(
            ([key, value]) => current.searchParams.get(key) === value,
        )
    );
}

function NavIcon({ icon }: { icon: NavItem['icon'] }) {
    return (
        <svg
            aria-hidden="true"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            strokeWidth="1.5"
        >
            {navIconPaths[icon].map((path) => (
                <path key={path} d={path} />
            ))}
        </svg>
    );
}

function Sidebar() {
    const {
        url,
        props: { inventory, purchasing, navBadges, ...shared },
    } = usePage();
    const can = useCan();
    const hasFeature = useFeature();
    const visible = navItems.filter(
        (item) =>
            [item.permission, ...(item.anyPermission ?? [])]
                .flat()
                .some((key) => can(key)) &&
            (!item.feature || hasFeature(item.feature)) &&
            (!item.anyFeature ||
                item.anyFeature.some((key) => hasFeature(key))) &&
            (!item.purchasingFeature ||
                purchasing?.features[item.purchasingFeature]) &&
            (!item.sharedFlag || shared[item.sharedFlag] === true),
    );

    const [open, setOpen] = useState<Partial<Record<NavGroup, boolean>>>({});
    const activeItem = visible
        .filter((item) => isActive(item, url))
        .sort((a, b) => b.href().length - a.href().length)[0];
    const activeGroup = activeItem?.group;
    const isOpen = (group: NavGroup) => open[group] ?? group === activeGroup;

    return (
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
                    <p className="text-xs text-muted-foreground">Operations</p>
                </div>
            </div>
            <nav aria-label="Main" className="grid gap-3">
                {navGroups.map((group) => {
                    const items = visible.filter(
                        (item) => item.group === group,
                    );

                    if (items.length === 0) {
                        return null;
                    }

                    return (
                        <Collapsible
                            key={group}
                            open={isOpen(group)}
                            onOpenChange={(open) =>
                                setOpen((state) => ({
                                    ...state,
                                    [group]: open,
                                }))
                            }
                            className="grid gap-0.5"
                        >
                            <CollapsibleTrigger className="group flex items-center justify-between rounded-md px-2 py-1 text-xs text-muted-foreground hover:text-foreground focus-visible:ring-[3px] focus-visible:ring-ring/50 focus-visible:outline-none">
                                {group}
                                <svg
                                    aria-hidden="true"
                                    viewBox="0 0 24 24"
                                    fill="none"
                                    stroke="currentColor"
                                    strokeWidth="2"
                                    className="size-3 transition-transform group-data-[state=open]:rotate-90"
                                >
                                    <path d="m9 6 6 6-6 6" />
                                </svg>
                            </CollapsibleTrigger>
                            <CollapsibleContent className="grid gap-0.5">
                                {items.map((item) => {
                                    const active = item.key === activeItem?.key;

                                    return (
                                        <Button
                                            key={item.key}
                                            asChild
                                            variant={
                                                active ? 'secondary' : 'ghost'
                                            }
                                            size="sm"
                                            className={
                                                'justify-start ' +
                                                (active
                                                    ? 'font-semibold'
                                                    : 'font-normal')
                                            }
                                        >
                                            <Link
                                                href={item.href()}
                                                aria-current={
                                                    active ? 'page' : undefined
                                                }
                                            >
                                                <NavIcon icon={item.icon} />
                                                {item.label}
                                                {item.badge &&
                                                    (navBadges?.[item.badge] ??
                                                        0) > 0 && (
                                                        <span className="ml-auto rounded-full bg-primary px-1.5 text-[11px] leading-5 font-medium text-primary-foreground tabular-nums">
                                                            {
                                                                navBadges?.[
                                                                    item.badge
                                                                ]
                                                            }
                                                        </span>
                                                    )}
                                            </Link>
                                        </Button>
                                    );
                                })}
                            </CollapsibleContent>
                        </Collapsible>
                    );
                })}
            </nav>
            {inventory && (
                <div className="mt-auto hidden gap-1 border-t border-border px-2 pt-3 md:grid">
                    <p className="text-xs text-muted-foreground">
                        Business profile
                    </p>
                    <p className="text-sm font-medium">
                        {inventory.profile_label}
                    </p>
                </div>
            )}
        </aside>
    );
}

export default function AppLayout({
    title,
    breadcrumbs,
    actions,
    children,
}: {
    title: string;
    breadcrumbs: Breadcrumb[];
    actions?: ReactNode;
    children: ReactNode;
}) {
    const {
        flash,
        props: { errors },
    } = usePage();
    const canViewPositions = useCan()('hr.positions.view');

    return (
        <div className="min-h-dvh bg-background text-foreground md:grid md:grid-cols-[16rem_minmax(0,1fr)]">
            <Head title={title} />
            <Sidebar />
            <div className="min-w-0">
                <header className="flex min-h-14 items-center justify-between gap-3 border-b border-border px-4 sm:px-8">
                    <nav
                        aria-label="Breadcrumb"
                        className="flex min-w-0 items-center gap-2 text-sm"
                    >
                        {breadcrumbs.map((crumb, position) => {
                            const last = position === breadcrumbs.length - 1;

                            return (
                                <Fragment key={position}>
                                    {position > 0 && (
                                        <span
                                            aria-hidden="true"
                                            className="text-muted-foreground"
                                        >
                                            ›
                                        </span>
                                    )}
                                    {crumb.href && !last ? (
                                        <Link
                                            href={crumb.href}
                                            className="text-muted-foreground hover:underline"
                                        >
                                            {crumb.label}
                                        </Link>
                                    ) : (
                                        <span
                                            aria-current={
                                                last ? 'page' : undefined
                                            }
                                            className={
                                                last
                                                    ? 'truncate'
                                                    : 'text-muted-foreground'
                                            }
                                        >
                                            {crumb.label}
                                        </span>
                                    )}
                                </Fragment>
                            );
                        })}
                    </nav>
                    <div className="flex items-center gap-2">
                        {actions}
                        <AppearanceToggle />
                    </div>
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
                    {errors.job_position_id && canViewPositions && (
                        <Link
                            href={positionsIndex()}
                            className="justify-self-start text-sm underline underline-offset-4"
                        >
                            View job positions
                        </Link>
                    )}
                    {children}
                </main>
            </div>
        </div>
    );
}
