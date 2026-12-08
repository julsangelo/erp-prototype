import AppLayout from '@/layouts/app-layout';
import { index, show } from '@/routes/users';
import type { DirectoryFilters, RoleOption, UserDetails } from './directory';
import UserForm from './user-form';

export default function EditUser({
    user,
    filters,
    roles,
}: {
    user: UserDetails;
    filters: DirectoryFilters;
    roles: RoleOption[];
}) {
    const query = { query: filters };

    return (
        <AppLayout
            title="Edit user"
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Users', href: index(query).url },
                { label: user.name, href: show(user.id, query).url },
                { label: 'Edit user' },
            ]}
        >
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Edit user
                </h1>
                <p className="text-sm text-muted-foreground">
                    Update {user.name}’s profile and workspace access.
                </p>
            </div>
            <UserForm
                key={user.id}
                user={user}
                filters={filters}
                roles={roles}
            />
        </AppLayout>
    );
}
