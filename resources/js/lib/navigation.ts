import { index as hrTimekeeping } from '@/routes/hr/timekeeping';
import {
    accountingNavIconPaths,
    accountingNavItems,
} from '@/lib/accounting-navigation';
import type { AccountingNavIcon } from '@/lib/accounting-navigation';
import {
    purchasingNavIconPaths,
    purchasingNavItems,
} from '@/lib/purchasing-navigation';
import type { PurchasingNavIcon } from '@/lib/purchasing-navigation';
import { recostNavIconPaths, recostNavItems } from '@/lib/recost-navigation';
import type { RecostNavIcon } from '@/lib/recost-navigation';
import { index as activity } from '@/routes/activity';
import { overview as hrOverview } from '@/routes/hr';
import { index as hrAttendance } from '@/routes/hr/attendance';
import { index as hrCompensation } from '@/routes/hr/compensation';
import { index as hrDepartments } from '@/routes/hr/departments';
import { index as hrEmployees } from '@/routes/hr/employees';
import { index as hrEmploymentClassifications } from '@/routes/hr/employment-classifications';
import { index as hrHolidayCalendars } from '@/routes/hr/holiday-calendars';
import { index as hrLeaveBalances } from '@/routes/hr/leave-balances';
import { index as hrLeaveRequests } from '@/routes/hr/leave-requests';
import { index as hrLeaveTypes } from '@/routes/hr/leave-types';
import { index as hrMyTeam } from '@/routes/hr/my-team';
import { index as hrPayrollComponents } from '@/routes/hr/payroll-components';
import { index as hrPayrollRules } from '@/routes/hr/payroll-rules';
import { index as hrPayrollRuns } from '@/routes/hr/payroll-runs';
import { index as hrPayrollGroups } from '@/routes/hr/payroll-groups';
import { index as hrPositions } from '@/routes/hr/positions';
import { index as hrReportingLines } from '@/routes/hr/reporting-lines';
import { index as hrWorkSchedules } from '@/routes/hr/work-schedules';
import { index as hrWorksites } from '@/routes/hr/worksites';
import { overview } from '@/routes/inventory';
import { index as approvals } from '@/routes/inventory/approvals';
import { index as counts } from '@/routes/inventory/counts';
import { index as documents } from '@/routes/inventory/documents';
import { index as items } from '@/routes/inventory/items';
import { index as lots } from '@/routes/inventory/lots';
import { index as qualityHold } from '@/routes/inventory/qc';
import { index as replenishment } from '@/routes/inventory/replenishment';
import { index as journals } from '@/routes/accounting/journals';
import { bir, book, costVariance, valuation } from '@/routes/inventory/reports';
import { edit as inventorySettings } from '@/routes/inventory/settings';
import { index as stock } from '@/routes/inventory/stock';
import { index as boms } from '@/routes/manufacturing/boms';
import { index as productionOrders } from '@/routes/manufacturing/orders';
import { index as materialPlanning } from '@/routes/manufacturing/planning';
import { index as workCenters } from '@/routes/manufacturing/work-centers';
import { index as roles } from '@/routes/roles';
import { index as users } from '@/routes/users';
import type { FeatureKey } from '@/types/inventory';
import type { PurchasingFeatureKey } from '@/types/purchasing';

export type NavGroup =
    | 'Human Resources'
    | 'Inventory'
    | 'Manufacturing'
    | 'Purchasing'
    | 'Accounting'
    | 'Reports'
    | 'Settings';

export type NavIcon =
    | 'overview'
    | 'items'
    | 'stock'
    | 'documents'
    | 'counts'
    | 'lots'
    | 'quality'
    | 'replenish'
    | 'approvals'
    | 'bom'
    | 'production'
    | 'workcenter'
    | 'planning'
    | 'valuation'
    | 'report'
    | 'variance'
    | 'journal'
    | 'settings'
    | 'users'
    | 'roles'
    | 'activity'
    | PurchasingNavIcon
    | AccountingNavIcon
    | RecostNavIcon;

export type NavItem = {
    key: string;
    label: string;
    group: NavGroup;
    href: () => string;
    icon: NavIcon;
    /** A single key, or a list meaning any-of. */
    permission: string | string[];
    /** Also shown to users holding any of these keys. */
    anyPermission?: string[];
    feature?: FeatureKey;
    /** Shown when any of these features is on. */
    anyFeature?: FeatureKey[];
    purchasingFeature?: PurchasingFeatureKey;
    badge?: NavBadgeKey;
    /** Shown only while this boolean shared page prop is true. */
    sharedFlag?: 'recostMenu';
};

export type NavBadgeKey = 'approvals' | 'qc' | 'replen' | 'production';

export const navGroups: NavGroup[] = [
    'Inventory',
    'Manufacturing',
    'Purchasing',
    'Human Resources',
    'Accounting',
    'Reports',
    'Settings',
];

// Later phases append entries here (Overview, Items, Stock on hand, Stock
// documents, Stock counts, Bills of materials, Production orders, ...).
export const navItems: NavItem[] = [
    {
        key: 'hr-overview',
        label: 'Overview',
        group: 'Human Resources',
        href: () => hrOverview().url,
        icon: 'users',
        permission: 'hr.overview.view',
    },
    {
        key: 'hr-employees',
        label: 'Employees',
        group: 'Human Resources',
        href: () => hrEmployees().url,
        icon: 'users',
        permission: 'hr.employees.view',
    },
    {
        key: 'hr-reporting-lines',
        label: 'Reporting lines',
        group: 'Human Resources',
        href: () => hrReportingLines().url,
        icon: 'roles',
        permission: 'hr.employees.view',
    },
    {
        key: 'hr-my-team',
        label: 'My team',
        group: 'Human Resources',
        href: () => hrMyTeam().url,
        icon: 'users',
        permission: 'hr.employees.team.view',
    },
    {
        key: 'hr-timekeeping',
        label: 'Timekeeping',
        group: 'Human Resources',
        href: () => hrTimekeeping().url,
        icon: 'counts',
        permission: ['hr.timekeeping.view', 'hr.employees.team.view'],
    },
    {
        key: 'hr-attendance',
        label: 'Attendance',
        group: 'Human Resources',
        href: () => hrAttendance().url,
        icon: 'counts',
        permission: 'hr.timekeeping.view',
    },
    {
        key: 'hr-work-schedules',
        label: 'Work schedules',
        group: 'Human Resources',
        href: () => hrWorkSchedules().url,
        icon: 'settings',
        permission: 'hr.schedules.view',
    },
    {
        key: 'hr-holiday-calendars',
        label: 'Holiday calendars',
        group: 'Human Resources',
        href: () => hrHolidayCalendars().url,
        icon: 'settings',
        permission: 'hr.schedules.view',
    },
    {
        key: 'hr-leave-types',
        label: 'Leave types',
        group: 'Human Resources',
        href: () => hrLeaveTypes().url,
        icon: 'settings',
        permission: 'hr.leave.view',
    },
    {
        key: 'hr-leave-requests',
        label: 'Leave requests',
        group: 'Human Resources',
        href: () => hrLeaveRequests().url,
        icon: 'approvals',
        permission: ['hr.leave.view', 'hr.leave.request', 'hr.leave.approve'],
    },
    {
        key: 'hr-leave-balances',
        label: 'Leave balances',
        group: 'Human Resources',
        href: () => hrLeaveBalances().url,
        icon: 'journal',
        permission: 'hr.leave.view',
    },
    {
        key: 'hr-compensation',
        label: 'Compensation',
        group: 'Human Resources',
        href: () => hrCompensation().url,
        icon: 'journal',
        permission: [
            'hr.payroll.compensation.view',
            'hr.payroll.compensation.manage',
        ],
    },
    {
        key: 'hr-worksites',
        label: 'Worksites',
        group: 'Human Resources',
        href: () => hrWorksites().url,
        icon: 'users',
        permission: 'hr.worksites.view',
    },
    {
        key: 'hr-departments',
        label: 'Departments',
        group: 'Human Resources',
        href: () => hrDepartments().url,
        icon: 'users',
        permission: 'hr.departments.view',
    },
    {
        key: 'hr-positions',
        label: 'Job positions',
        group: 'Human Resources',
        href: () => hrPositions().url,
        icon: 'roles',
        permission: 'hr.positions.view',
    },
    {
        key: 'hr-employment-classifications',
        label: 'Employment classifications',
        group: 'Human Resources',
        href: () => hrEmploymentClassifications().url,
        icon: 'roles',
        permission: 'hr.settings.manage',
    },
    {
        key: 'hr-payroll-runs',
        label: 'Payroll runs',
        group: 'Human Resources',
        href: () => hrPayrollRuns().url,
        icon: 'activity',
        permission: 'hr.payroll.runs.view',
    },
    {
        key: 'hr-payroll-components',
        label: 'Payroll components',
        group: 'Human Resources',
        href: () => hrPayrollComponents().url,
        icon: 'settings',
        permission: 'hr.payroll.components.manage',
    },
    {
        key: 'hr-payroll-rules',
        label: 'Statutory payroll rules',
        group: 'Human Resources',
        href: () => hrPayrollRules().url,
        icon: 'settings',
        permission: 'hr.payroll.rules.view',
    },
    {
        key: 'hr-payroll-groups',
        label: 'Payroll groups',
        group: 'Human Resources',
        href: () => hrPayrollGroups().url,
        icon: 'settings',
        permission: 'hr.payroll.settings.manage',
    },
    {
        key: 'hr-activity',
        label: 'HR activity',
        group: 'Human Resources',
        href: () => activity.url({ query: { module: 'hr' } }),
        icon: 'activity',
        permission: 'hr.audit.view',
    },
    {
        key: 'hr-payroll-activity',
        label: 'Payroll activity',
        group: 'Human Resources',
        href: () => activity.url({ query: { module: 'payroll' } }),
        icon: 'activity',
        permission: 'hr.payroll.audit.view',
    },
    {
        key: 'inventory-overview',
        label: 'Overview',
        group: 'Inventory',
        href: () => overview().url,
        icon: 'overview',
        permission: 'inventory.items.view',
    },
    {
        key: 'inventory-items',
        label: 'Items',
        group: 'Inventory',
        href: () => items().url,
        icon: 'items',
        permission: 'inventory.items.view',
    },
    {
        key: 'inventory-stock',
        label: 'Stock on hand',
        group: 'Inventory',
        href: () => stock().url,
        icon: 'stock',
        permission: 'inventory.items.view',
    },
    {
        key: 'inventory-documents',
        label: 'Stock documents',
        group: 'Inventory',
        href: () => documents().url,
        icon: 'documents',
        permission: 'inventory.items.view',
    },
    {
        key: 'inventory-counts',
        label: 'Stock counts',
        group: 'Inventory',
        href: () => counts().url,
        icon: 'counts',
        permission: 'inventory.items.view',
    },
    {
        key: 'inventory-lots',
        label: 'Lots & serials',
        group: 'Inventory',
        href: () => lots().url,
        icon: 'lots',
        permission: 'inventory.items.view',
        anyFeature: ['lots', 'serials'],
    },
    {
        key: 'inventory-qc',
        label: 'Quality hold',
        group: 'Inventory',
        href: () => qualityHold().url,
        icon: 'quality',
        permission: 'inventory.items.view',
        feature: 'quality_hold',
        badge: 'qc',
    },
    {
        key: 'inventory-replenishment',
        label: 'Replenishment',
        group: 'Inventory',
        href: () => replenishment().url,
        icon: 'replenish',
        permission: 'inventory.items.view',
        badge: 'replen',
    },
    {
        key: 'inventory-approvals',
        label: 'Approvals',
        group: 'Inventory',
        href: () => approvals().url,
        icon: 'approvals',
        permission: 'inventory.items.view',
        badge: 'approvals',
    },
    ...recostNavItems,
    {
        key: 'reports-valuation',
        label: 'Stock valuation',
        group: 'Reports',
        href: () => valuation().url,
        icon: 'valuation',
        permission: 'inventory.reports.view',
    },
    {
        key: 'reports-bir',
        label: 'BIR inventory list',
        group: 'Reports',
        href: () => bir().url,
        icon: 'report',
        permission: 'inventory.reports.view',
    },
    {
        key: 'reports-book',
        label: 'Inventory book',
        group: 'Reports',
        href: () => book().url,
        icon: 'report',
        permission: 'inventory.reports.view',
    },
    {
        key: 'variance',
        label: 'Cost variance',
        group: 'Reports',
        href: () => costVariance().url,
        icon: 'variance',
        permission: 'inventory.reports.view',
        feature: 'manufacturing',
    },
    {
        key: 'journal',
        label: 'Journal entries',
        group: 'Reports',
        href: () => journals().url,
        icon: 'journal',
        permission: 'inventory.reports.view',
        anyPermission: ['accounting.journals.post'],
    },
    {
        key: 'manufacturing-boms',
        label: 'Bills of materials',
        group: 'Manufacturing',
        href: () => boms().url,
        icon: 'bom',
        permission: 'manufacturing.view',
        feature: 'manufacturing',
    },
    {
        key: 'manufacturing-orders',
        label: 'Production orders',
        group: 'Manufacturing',
        href: () => productionOrders().url,
        icon: 'production',
        permission: 'manufacturing.view',
        feature: 'manufacturing',
        badge: 'production',
    },
    {
        key: 'manufacturing-work-centers',
        label: 'Work centers',
        group: 'Manufacturing',
        href: () => workCenters().url,
        icon: 'workcenter',
        permission: 'manufacturing.view',
        feature: 'manufacturing',
    },
    {
        key: 'manufacturing-planning',
        label: 'Material planning',
        group: 'Manufacturing',
        href: () => materialPlanning().url,
        icon: 'planning',
        permission: 'manufacturing.view',
        feature: 'manufacturing',
    },
    {
        key: 'inventory-settings',
        label: 'Inventory settings',
        group: 'Settings',
        href: () => inventorySettings().url,
        icon: 'settings',
        permission: 'inventory.settings.manage',
    },
    {
        key: 'users',
        label: 'Users',
        group: 'Settings',
        href: () => users().url,
        icon: 'users',
        permission: 'users.manage',
    },
    {
        key: 'roles',
        label: 'Roles & permissions',
        group: 'Settings',
        href: () => roles().url,
        icon: 'roles',
        permission: 'users.manage',
    },
    {
        key: 'activity',
        label: 'Activity log',
        group: 'Settings',
        href: () => activity().url,
        icon: 'activity',
        permission: 'inventory.audit.view',
    },
    ...purchasingNavItems,
    ...accountingNavItems,
];

export const navIconPaths: Record<NavIcon, string[]> = {
    overview: [
        'M4 3h5a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Z',
        'M15 3h5a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1h-5a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Z',
        'M15 12h5a1 1 0 0 1 1 1v7a1 1 0 0 1-1 1h-5a1 1 0 0 1-1-1v-7a1 1 0 0 1 1-1Z',
        'M4 16h5a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1Z',
    ],
    items: ['m21 8-9-5-9 5 9 5 9-5Z', 'M3 8v8l9 5 9-5V8M12 13v8'],
    stock: ['M3 21V9l9-6 9 6v12', 'M8 21v-7h8v7'],
    documents: ['M7 7h11l-3-3M17 17H6l3 3'],
    counts: [
        'M7 3h10a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2Z',
        'm9 12 2 2 4-4',
    ],
    lots: ['M4 7h16M4 12h16M4 17h10', 'M18 15v6M15 18h6'],
    quality: [
        'M12 3 4 6v6c0 4.5 3.2 8 8 9 4.8-1 8-4.5 8-9V6l-8-3Z',
        'M12 8v5M12 16h0',
    ],
    replenish: [
        'M4 12a8 8 0 0 1 14-5.3L20 9',
        'M20 4v5h-5',
        'M20 12a8 8 0 0 1-14 5.3L4 15',
        'M4 20v-5h5',
    ],
    approvals: ['M4 4h16v12H8l-4 4V4Z', 'm9 10 2 2 4-4'],
    bom: [
        'M10 3h4a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Z',
        'M4 16h4a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1Z',
        'M16 16h4a1 1 0 0 1 1 1v3a1 1 0 0 1-1 1h-4a1 1 0 0 1-1-1v-3a1 1 0 0 1 1-1Z',
        'M12 8v4M6 16v-4h12v4',
    ],
    production: ['M3 21V10l6 4V10l6 4V6l6 4v11Z'],
    workcenter: ['M4 20h16M6 20V9h4v11M14 20V5h4v15', 'M6 13h4M14 9h4M14 13h4'],
    planning: ['M4 5h16v15H4Z', 'M4 9h16M9 5v15M15 5v15', 'M8 2v3M16 2v3'],
    valuation: ['M4 20V10M10 20V4M16 20v-7M22 20H2'],
    report: ['M14 3H6v18h12V7l-4-4Z', 'M14 3v4h4M9 13h6M9 17h6'],
    variance: ['M3 12h18', 'M7 8l-4 4 4 4', 'M17 8l4 4-4 4', 'M12 4v16'],
    journal: [
        'M5 3h12a2 2 0 0 1 2 2v16H7a2 2 0 0 1-2-2V3Z',
        'M9 8h6M9 12h6M9 16h3',
    ],
    settings: [
        'M4 6h10M18 6h2M4 12h4M12 12h8M4 18h12M20 18h0',
        'M16 4a2 2 0 1 0 0 4 2 2 0 0 0 0-4Z',
        'M10 10a2 2 0 1 0 0 4 2 2 0 0 0 0-4Z',
        'M18 16a2 2 0 1 0 0 4 2 2 0 0 0 0-4Z',
    ],
    roles: [
        'M12 3 4 6v6c0 4.5 3.2 8 8 9 4.8-1 8-4.5 8-9V6l-8-3Z',
        'm9 12 2 2 4-4',
    ],
    activity: ['M3 12h4l3-8 4 16 3-8h4'],
    users: [
        'M9 3a4 4 0 1 0 0 8 4 4 0 0 0 0-8Z',
        'M2 21v-2a4 4 0 0 1 4-4h6a4 4 0 0 1 4 4v2M16 3a4 4 0 0 1 0 8M22 21v-2a4 4 0 0 0-3-4',
    ],
    ...purchasingNavIconPaths,
    ...accountingNavIconPaths,
    ...recostNavIconPaths,
};
