import type { NavItem } from '@/lib/navigation';
import { index as recostJobs } from '@/routes/accounting/recost';

export type RecostNavIcon = 'recost';

/**
 * Accounting > Recost jobs. Shown to users who can view costs or run recost
 * jobs, when Inventory settings > "Recost after back-dated postings" is on or
 * the company already has a job (shared prop `recostMenu`).
 */
export const recostNavItems: NavItem[] = [
    {
        key: 'recost',
        label: 'Recost jobs',
        group: 'Accounting',
        href: () => recostJobs().url,
        icon: 'recost',
        permission: ['inventory.costs.view', 'inventory.recost.run'],
        sharedFlag: 'recostMenu',
    },
];

export const recostNavIconPaths: Record<RecostNavIcon, string[]> = {
    recost: [
        'M4 12a8 8 0 0 1 13.7-5.7L20 8.5',
        'M20 4v4.5h-4.5',
        'M9 15.5c.6.9 1.7 1.5 3 1.5 1.9 0 3-1 3-2.3 0-3-6-1.6-6-4.4C9 9 10.1 8 12 8c1.3 0 2.4.6 3 1.5',
        'M12 6.5V8M12 17v1.5',
    ],
};
