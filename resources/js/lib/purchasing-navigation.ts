import type { NavItem } from '@/lib/navigation';
import { index as approvals } from '@/routes/purchasing/approvals';
import { edit as purchasingSettings } from '@/routes/purchasing/settings';
import { index as suppliers } from '@/routes/purchasing/suppliers';

export type PurchasingNavIcon = 'suppliers' | 'approvals';

// Purchase requests and purchase orders join this list when their routes exist (P1b).
export const purchasingNavItems: NavItem[] = [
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
    suppliers: [
        'M3 21V8l6-4 6 4v13',
        'M15 21V11h6v10',
        'M2 21h20M7 10h4M7 14h4M7 18h4',
    ],
    approvals: ['M4 4h16v12H4Z', 'M8 20h8M12 16v4', 'm9 10 2 2 4-4'],
};
