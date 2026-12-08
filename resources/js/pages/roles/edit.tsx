import { Link, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import { index, update } from '@/routes/roles';
import type { PermissionGroup, Role } from './types';

const invalidLabel = 'data-invalid:text-xs data-invalid:text-destructive';
const fieldStyle =
    'h-10 shadow-none aria-invalid:text-xs aria-invalid:text-destructive aria-invalid:focus-visible:border-destructive dark:bg-muted/50';

export default function EditRole({
    role,
    permissionGroups,
}: {
    role: Role;
    permissionGroups: PermissionGroup[];
}) {
    const form = useForm({
        name: role.name,
        description: role.description ?? '',
        permissions: role.permissions,
    });
    const errors = form.errors as Record<string, string | undefined>;

    function toggle(key: string, checked: boolean) {
        form.setData(
            'permissions',
            checked
                ? [...form.data.permissions, key]
                : form.data.permissions.filter((item) => item !== key),
        );
        form.clearErrors('permissions');
    }

    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.clearErrors();
        form.submit(update(role.id), { preserveScroll: true });
    }

    return (
        <AppLayout
            title={'Edit ' + role.name}
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Roles & permissions', href: index().url },
                { label: 'Edit role' },
            ]}
        >
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Edit role
                </h1>
                <p className="text-sm text-muted-foreground">
                    Change the name and permissions for {role.name}. Changes
                    apply to {role.users_count}{' '}
                    {role.users_count === 1 ? 'user' : 'users'} straight away.
                </p>
            </div>
            <form onSubmit={submit} noValidate className="grid gap-4">
                <Card className="shadow-none">
                    <CardHeader>
                        <CardTitle>Role details</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-5">
                        <div className="grid gap-2">
                            <Label
                                htmlFor="role-name"
                                data-invalid={Boolean(errors.name) || undefined}
                                className={invalidLabel}
                            >
                                Name
                            </Label>
                            <Input
                                id="role-name"
                                name="name"
                                value={form.data.name}
                                maxLength={255}
                                className={fieldStyle}
                                onChange={(event) => {
                                    form.setData('name', event.target.value);
                                    form.clearErrors('name');
                                }}
                                aria-invalid={Boolean(errors.name)}
                                aria-describedby={
                                    errors.name ? 'role-name-error' : undefined
                                }
                            />
                            <FieldError
                                id="role-name-error"
                                message={errors.name}
                            />
                        </div>
                        <div className="grid gap-2">
                            <Label
                                htmlFor="role-description"
                                data-invalid={
                                    Boolean(errors.description) || undefined
                                }
                                className={invalidLabel}
                            >
                                Description
                            </Label>
                            <Input
                                id="role-description"
                                name="description"
                                value={form.data.description}
                                maxLength={500}
                                className={fieldStyle}
                                onChange={(event) => {
                                    form.setData(
                                        'description',
                                        event.target.value,
                                    );
                                    form.clearErrors('description');
                                }}
                                aria-invalid={Boolean(errors.description)}
                                aria-describedby={
                                    errors.description
                                        ? 'role-description-error'
                                        : undefined
                                }
                            />
                            <FieldError
                                id="role-description-error"
                                message={errors.description}
                            />
                        </div>
                    </CardContent>
                </Card>

                <FieldError
                    id="permissions-error"
                    message={errors.permissions}
                />
                {permissionGroups.map((group) => (
                    <fieldset
                        key={group.group}
                        className="overflow-hidden rounded-lg border border-border"
                    >
                        <legend className="sr-only">{group.label}</legend>
                        <h2
                            aria-hidden="true"
                            className="border-b border-border bg-muted/50 px-4 py-3 text-[15px] font-semibold"
                        >
                            {group.label}
                        </h2>
                        {group.permissions.map((permission) => {
                            const id = 'permission-' + permission.key;

                            return (
                                <div
                                    key={permission.key}
                                    className="flex items-start gap-3 border-t border-border/60 px-4 py-3 first:border-t-0"
                                >
                                    <input
                                        id={id}
                                        type="checkbox"
                                        checked={form.data.permissions.includes(
                                            permission.key,
                                        )}
                                        onChange={(event) =>
                                            toggle(
                                                permission.key,
                                                event.target.checked,
                                            )
                                        }
                                        aria-describedby={id + '-help'}
                                        className="mt-1 size-4 shrink-0 accent-primary"
                                    />
                                    <div className="grid gap-0.5">
                                        <Label
                                            htmlFor={id}
                                            className="flex flex-wrap items-center gap-2"
                                        >
                                            <code className="font-mono text-xs">
                                                {permission.key}
                                            </code>
                                            {permission.is_new && (
                                                <StatusBadge tone="info">
                                                    New
                                                </StatusBadge>
                                            )}
                                        </Label>
                                        <p
                                            id={id + '-help'}
                                            className="text-xs text-muted-foreground"
                                        >
                                            {permission.description}
                                        </p>
                                    </div>
                                </div>
                            );
                        })}
                    </fieldset>
                ))}

                <div className="flex justify-end gap-2 border-t pt-4">
                    <Button asChild variant="outline" size="sm">
                        <Link href={index()}>Cancel</Link>
                    </Button>
                    <Button type="submit" size="sm" disabled={form.processing}>
                        {form.processing ? 'Saving…' : 'Save role'}
                    </Button>
                </div>
            </form>
        </AppLayout>
    );
}

function FieldError({ id, message }: { id: string; message?: string }) {
    return message ? (
        <p id={id} role="alert" className="text-xs text-destructive">
            {message}
        </p>
    ) : null;
}
