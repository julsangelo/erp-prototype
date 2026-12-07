import { Link, useForm } from '@inertiajs/react';
import { useState } from 'react';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import StatusBadge from '@/components/status-badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { showUserActionToast } from '@/components/user-action-notice';
import { userActionErrors } from '@/lib/user-action-errors';
import AppLayout from '@/layouts/app-layout';
import { destroy, edit, index, resendSetup } from '@/routes/users';
import { formatJoinedDate, statusLabels } from './directory';
import type { DirectoryFilters, UserDetails } from './directory';

export default function ViewUser({
    user,
    filters,
    setupPending,
}: {
    user: UserDetails;
    filters: DirectoryFilters;
    setupPending: boolean;
}) {
    const resendForm = useForm({});
    const deleteForm = useForm<{ user?: string }>({});
    const [confirmingDelete, setConfirmingDelete] = useState(false);
    const query = { query: filters };
    const details = [
        ['Full name', user.name],
        ['Email', user.email],
        ['Role', user.role_name],
        [
            'Status',
            <StatusBadge
                key="status"
                tone={user.status === 'active' ? 'success' : 'muted'}
            >
                {statusLabels[user.status]}
            </StatusBadge>,
        ],
        ['Joined', formatJoinedDate(user.created_at)],
        ['User ID', user.id],
    ] as const;

    return (
        <AppLayout
            title={user.name}
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Users', href: index(query).url },
                { label: user.name },
            ]}
        >
            <div className="flex flex-wrap items-start justify-between gap-4">
                <div className="grid gap-1">
                    <h1 className="text-2xl font-semibold tracking-tight">
                        {user.name}
                    </h1>
                    <p className="text-sm text-muted-foreground">
                        View this user’s account details and workspace access.
                    </p>
                </div>
                <Button asChild size="sm">
                    <Link href={edit(user.id, query)}>Edit user</Link>
                </Button>
            </div>

            <div className="grid min-w-0 gap-4">
                <Card className="shadow-none">
                    <CardHeader className="text-center">
                        <CardTitle>Account details</CardTitle>
                        <CardDescription>
                            Profile, role, and membership information.
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-4 border-t pt-4 sm:grid-cols-2">
                            {details.map(([label, value]) => (
                                <div key={label} className="grid gap-1">
                                    <dt className="text-xs text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="text-sm font-medium wrap-anywhere">
                                        {value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                        {setupPending && (
                            <div className="mt-4 flex flex-wrap items-center justify-between gap-2 border-t pt-4">
                                <p className="text-sm text-muted-foreground">
                                    Password setup pending
                                </p>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    disabled={resendForm.processing}
                                    onClick={() =>
                                        resendForm.submit(
                                            resendSetup(user.id, query),
                                            { preserveScroll: true },
                                        )
                                    }
                                >
                                    Resend setup link
                                </Button>
                            </div>
                        )}
                    </CardContent>
                </Card>

                <Card className="shadow-none">
                    <CardContent className="flex flex-wrap items-center justify-between gap-4">
                        <div className="grid gap-1">
                            <h2 className="text-sm font-semibold">
                                Delete user
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Permanently remove this account and its
                                workspace access.
                            </p>
                        </div>
                        <AlertDialog
                            open={confirmingDelete}
                            onOpenChange={(open) => {
                                if (!deleteForm.processing) {
                                    deleteForm.clearErrors();
                                    setConfirmingDelete(open);
                                }
                            }}
                        >
                            <AlertDialogTrigger asChild>
                                <Button variant="outline" size="sm">
                                    Delete user
                                </Button>
                            </AlertDialogTrigger>
                            <AlertDialogContent size="sm">
                                <AlertDialogHeader>
                                    <AlertDialogTitle>
                                        Delete {user.name}?
                                    </AlertDialogTitle>
                                    <AlertDialogDescription>
                                        This will permanently remove their
                                        account and workspace access.
                                    </AlertDialogDescription>
                                </AlertDialogHeader>
                                {deleteForm.errors.user && (
                                    <p
                                        role="alert"
                                        className="text-sm text-destructive"
                                    >
                                        {deleteForm.errors.user}
                                    </p>
                                )}
                                <AlertDialogFooter>
                                    <AlertDialogCancel
                                        disabled={deleteForm.processing}
                                    >
                                        Cancel
                                    </AlertDialogCancel>
                                    <Button
                                        disabled={deleteForm.processing}
                                        onClick={() => {
                                            deleteForm.clearErrors();
                                            deleteForm.submit(
                                                destroy(user.id, query),
                                                {
                                                    ...userActionErrors(
                                                        'delete',
                                                        (message) =>
                                                            showUserActionToast(
                                                                {
                                                                    type: 'error',
                                                                    message,
                                                                },
                                                            ),
                                                    ),
                                                    preserveScroll: true,
                                                    onSuccess: () =>
                                                        setConfirmingDelete(
                                                            false,
                                                        ),
                                                },
                                            );
                                        }}
                                    >
                                        {deleteForm.processing
                                            ? 'Deleting…'
                                            : 'Delete user'}
                                    </Button>
                                </AlertDialogFooter>
                            </AlertDialogContent>
                        </AlertDialog>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
