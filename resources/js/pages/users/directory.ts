export type DirectoryFilters = {
    search: string;
    per_page: number;
    page: number;
};

export type UserDetails = {
    id: number;
    name: string;
    email: string;
    role_id: number;
    role_name: string;
    status: string;
    created_at: string | null;
};

export type RoleOption = {
    id: number;
    name: string;
};

export const statusLabels: Record<string, string> = {
    active: 'Active',
    inactive: 'Inactive',
};

const joinedDate = new Intl.DateTimeFormat('en-US', {
    dateStyle: 'medium',
    timeZone: 'UTC',
});

export function formatJoinedDate(date: string | null) {
    return date ? joinedDate.format(new Date(date)) : '—';
}
