export type Role = {
    id: number;
    key: string;
    name: string;
    description: string | null;
    is_system: boolean;
    users_count: number;
    permissions: string[];
};

export type PermissionGroup = {
    group: string;
    label: string;
    permissions: {
        key: string;
        label: string;
        description: string;
        is_new: boolean;
    }[];
};
