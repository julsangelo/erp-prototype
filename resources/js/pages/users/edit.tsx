import type { DirectoryFilters, UserDetails } from './directory';
import UsersLayout from './layout';
import UserForm from './user-form';

export default function EditUser({
    user,
    filters,
}: {
    user: UserDetails;
    filters: DirectoryFilters;
}) {
    return (
        <UsersLayout title="Edit user" filters={filters}>
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Edit user
                </h1>
                <p className="text-sm text-muted-foreground">
                    Update {user.name}’s profile and workspace access.
                </p>
            </div>
            <UserForm key={user.id} user={user} filters={filters} />
        </UsersLayout>
    );
}
