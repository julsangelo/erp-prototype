export type DirectoryFilters = {
    search: string;
    per_page: number;
    page: number;
};

export type UserDetails = {
    id: number;
    name: string;
    email: string;
    role: string;
    status: string;
    created_at: string | null;
};

export const roleLabels: Record<string, string> = {
    admin: 'Admin',
    member: 'Member',
    viewer: 'Viewer',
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
