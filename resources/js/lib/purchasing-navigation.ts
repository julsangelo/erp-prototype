import type { NavItem } from '@/lib/navigation';
import { index as approvals } from '@/routes/purchasing/approvals';
import { index as requests } from '@/routes/purchasing/requests';
import { edit as purchasingSettings } from '@/routes/purchasing/settings';
import { index as suppliers } from '@/routes/purchasing/suppliers';

export type PurchasingNavIcon = 'requests' | 'suppliers' | 'approvals';

// Purchase orders join this list when their routes exist (P1b).
export const purchasingNavItems: NavItem[] = [
    {
        key: 'purchasing-requests',
        label: 'Purchase requests',
        group: 'Purchasing',
        href: () => requests().url,
        icon: 'requests',
        permission: 'purchasing.requests.create',
    },
    {
        key: 'purchasing-suppliers',
        label: 'Suppliers',
        group: 'Purchasing',
        href: () => suppliers().url,
        icon: 'suppliers',
        permission: 'purchasing.orders.view',
    },
    {
        key: 'purchasing-approvals',
        label: 'Approvals',
        group: 'Purchasing',
        href: () => approvals().url,
        icon: 'approvals',
        permission: 'purchasing.orders.approve',
    },
    {
        key: 'purchasing-settings',
        label: 'Purchasing settings',
        group: 'Settings',
        href: () => purchasingSettings().url,
        icon: 'settings',
        permission: 'purchasing.settings.manage',
    },
];

export const purchasingNavIconPaths: Record<PurchasingNavIcon, string[]> = {
    requests: ['M7 3h8l4 4v14H7Z', 'M15 3v4h4', 'M10 12h6M10 16h6'],
    suppliers: [
        'M3 21V8l6-4 6 4v13',
        'M15 21V11h6v10',
        'M2 21h20M7 10h4M7 14h4M7 18h4',
    ],
    approvals: ['M4 4h16v12H4Z', 'M8 20h8M12 16v4', 'm9 10 2 2 4-4'],
};
