import AppLayout from '@/layouts/app-layout';
import { index } from '@/routes/users';
import type { DirectoryFilters, RoleOption } from './directory';
import UserForm from './user-form';

export default function CreateUser({
    filters,
    roles,
}: {
    filters: DirectoryFilters;
    roles: RoleOption[];
}) {
    return (
        <AppLayout
            title="Create user"
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Users', href: index({ query: filters }).url },
                { label: 'Create user' },
            ]}
        >
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Create user
                </h1>
                <p className="text-sm text-muted-foreground">
                    Add a new account to your workspace.
                </p>
            </div>
            <UserForm filters={filters} roles={roles} />
        </AppLayout>
    );
}
