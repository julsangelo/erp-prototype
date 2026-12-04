import type { DirectoryFilters } from './directory';
import UsersLayout from './layout';
import UserForm from './user-form';

export default function CreateUser({ filters }: { filters: DirectoryFilters }) {
    return (
        <UsersLayout title="Create user" filters={filters}>
            <div className="grid gap-1">
                <h1 className="text-2xl font-semibold tracking-tight">
                    Create user
                </h1>
                <p className="text-sm text-muted-foreground">
                    Add a new account to your workspace.
                </p>
            </div>
            <UserForm filters={filters} />
        </UsersLayout>
    );
}
