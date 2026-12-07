import { Link } from '@inertiajs/react';
import { Fragment, useState } from 'react';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { edit } from '@/routes/roles';
import type { PermissionGroup, Role } from './types';

const ALL = 'all';

export default function RolesIndex({
    roles,
    permissionGroups,
}: {
    roles: Role[];
    permissionGroups: PermissionGroup[];
}) {
    const [tab, setTab] = useState(ALL);
    const total = permissionGroups.reduce(
        (sum, group) => sum + group.permissions.length,
        0,
    );
    const shown = permissionGroups.filter(
        (group) => tab === ALL || group.group === tab,
    );
    const tabs = [
        { value: ALL, label: 'All keys', count: total },
        ...permissionGroups.map((group) => ({
            value: group.group,
            label: group.label,
            count: group.permissions.length,
        })),
    ];

    return (
        <AppLayout
            title="Roles & permissions"
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Roles & permissions' },
            ]}
        >
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Roles & permissions
                </h1>
                <p className="text-sm text-muted-foreground">
                    Permission keys grouped into roles. Each user holds one
                    role.
                </p>
            </div>

            <section
                aria-label="Roles"
                className="grid grid-cols-[repeat(auto-fit,minmax(220px,1fr))] gap-3"
            >
                {roles.map((role) => (
                    <div
                        key={role.id}
                        className="grid content-between gap-3 rounded-lg border border-border p-4"
                    >
                        <div className="grid gap-1">
                            <span className="font-semibold">{role.name}</span>
                            <span className="text-xs text-muted-foreground">
                                {role.users_count}{' '}
                                {role.users_count === 1 ? 'user' : 'users'}
                            </span>
                        </div>
                        <Button
                            asChild
                            variant="outline"
                            size="sm"
                            className="w-fit"
                        >
                            <Link
                                href={edit(role.id)}
                                aria-label={'Edit role ' + role.name}
                            >
                                Edit role
                            </Link>
                        </Button>
                    </div>
                ))}
            </section>

            <section aria-label="Permission matrix" className="grid gap-3">
                <div
                    role="group"
                    aria-label="Filter by group"
                    className="flex flex-wrap gap-2"
                >
                    {tabs.map((item) => (
                        <Button
                            key={item.value}
                            type="button"
                            size="sm"
                            variant={tab === item.value ? 'default' : 'outline'}
                            aria-pressed={tab === item.value}
                            onClick={() => setTab(item.value)}
                        >
                            {item.label}
                            <span className="opacity-70">{item.count}</span>
                        </Button>
                    ))}
                </div>
                <div className="min-w-0 overflow-x-auto rounded-md border border-border">
                    <Table>
                        <TableHeader className="bg-muted/60">
                            <TableRow>
                                <TableHead scope="col">Permission</TableHead>
                                {roles.map((role) => (
                                    <TableHead
                                        key={role.id}
                                        scope="col"
                                        className="text-center"
                                    >
                                        {role.name}
                                    </TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {shown.map((group) => (
                                <Fragment key={group.group}>
                                    <TableRow className="bg-muted/30">
                                        <TableCell
                                            colSpan={roles.length + 1}
                                            className="text-xs font-semibold text-muted-foreground"
                                        >
                                            {group.label}
                                        </TableCell>
                                    </TableRow>
                                    {group.permissions.map((permission) => (
                                        <TableRow key={permission.key}>
                                            <TableCell className="whitespace-normal">
                                                <div className="grid gap-0.5">
                                                    <span className="flex flex-wrap items-center gap-2">
                                                        <code className="font-mono text-xs">
                                                            {permission.key}
                                                        </code>
                                                        {permission.is_new && (
                                                            <StatusBadge tone="info">
                                                                New
                                                            </StatusBadge>
                                                        )}
                                                    </span>
                                                    <span className="text-xs text-muted-foreground">
                                                        {permission.description}
                                                    </span>
                                                </div>
                                            </TableCell>
                                            {roles.map((role) => {
                                                const has =
                                                    role.permissions.includes(
                                                        permission.key,
                                                    );

                                                return (
                                                    <TableCell
                                                        key={role.id}
                                                        className="text-center"
                                                    >
                                                        {has ? (
                                                            <span aria-label="Allowed">
                                                                ✓
                                                            </span>
                                                        ) : (
                                                            <span
                                                                aria-label="Not allowed"
                                                                className="text-muted-foreground"
                                                            >
                                                                –
                                                            </span>
                                                        )}
                                                    </TableCell>
                                                );
                                            })}
                                        </TableRow>
                                    ))}
                                </Fragment>
                            ))}
                        </TableBody>
                    </Table>
                </div>
            </section>

            <div className="grid gap-2 rounded-lg border border-border bg-muted/35 p-4 text-sm text-muted-foreground">
                <p>
                    <b className="text-foreground">Segregation of duties.</b>{' '}
                    Whoever creates an adjustment or count cannot approve it,
                    even with the approve key.
                </p>
                <p>
                    <b className="text-foreground">Hidden costs.</b> Users
                    without inventory.costs.view never see cost or value
                    columns, on screen or in exports.
                </p>
            </div>
        </AppLayout>
    );
}
