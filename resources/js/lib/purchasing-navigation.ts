import type { NavItem } from '@/lib/navigation';
import { index as approvals } from '@/routes/purchasing/approvals';
import { index as debitMemos } from '@/routes/purchasing/debit-memos';
import { index as dropshipDeliveries } from '@/routes/purchasing/dropship';
import { index as exceptions } from '@/routes/purchasing/exceptions';
import { index as invoices } from '@/routes/purchasing/invoices';
import { index as landedCosts } from '@/routes/purchasing/landed-costs';
import { index as orders } from '@/routes/purchasing/orders';
import { index as agreements } from '@/routes/purchasing/agreements';
import { index as requests } from '@/routes/purchasing/requests';
import { index as returns } from '@/routes/purchasing/returns';
import { index as rfqs } from '@/routes/purchasing/rfqs';
import { edit as purchasingSettings } from '@/routes/purchasing/settings';
import { index as subcontractors } from '@/routes/purchasing/subcontractors';
import { index as suppliers } from '@/routes/purchasing/suppliers';
import { index as departments } from '@/routes/settings/departments';

export type PurchasingNavIcon =
    | 'requests'
    | 'orders'
    | 'suppliers'
    | 'inbox'
    | 'invoices'
    | 'exceptions'
    | 'memos'
    | 'returns'
    | 'rfqs'
    | 'agreements'
    | 'shipments'
    | 'dropship'
    | 'subcontractors'
    | 'departments';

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
        key: 'purchasing-orders',
        label: 'Purchase orders',
        group: 'Purchasing',
        href: () => orders().url,
        icon: 'orders',
        permission: 'purchasing.orders.view',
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
        key: 'purchasing-invoices',
        label: 'Supplier invoices',
        group: 'Purchasing',
        href: () => invoices().url,
        icon: 'invoices',
        permission: 'purchasing.orders.view',
    },
    {
        key: 'purchasing-exceptions',
        label: 'Matching exceptions',
        group: 'Purchasing',
        href: () => exceptions().url,
        icon: 'exceptions',
        permission: 'purchasing.orders.view',
    },
    {
        key: 'purchasing-debit-memos',
        label: 'Debit memos',
        group: 'Purchasing',
        href: () => debitMemos().url,
        icon: 'memos',
        permission: 'purchasing.orders.view',
    },
    {
        key: 'purchasing-returns',
        label: 'Returns to vendor',
        group: 'Purchasing',
        href: () => returns().url,
        icon: 'returns',
        permission: ['purchasing.returns.manage', 'purchasing.orders.view'],
        purchasingFeature: 'vendor_returns',
    },
    {
        key: 'purchasing-rfqs',
        label: 'RFQs',
        group: 'Purchasing',
        href: () => rfqs().url,
        icon: 'rfqs',
        permission: ['purchasing.rfq.manage', 'purchasing.orders.view'],
        purchasingFeature: 'rfq',
    },
    {
        key: 'purchasing-agreements',
        label: 'Blanket agreements',
        group: 'Purchasing',
        href: () => agreements().url,
        icon: 'agreements',
        permission: ['purchasing.agreements.manage', 'purchasing.orders.view'],
        purchasingFeature: 'blanket_agreements',
    },
    {
        key: 'purchasing-landed-costs',
        label: 'Import shipments',
        group: 'Purchasing',
        href: () => landedCosts().url,
        icon: 'shipments',
        permission: ['purchasing.orders.view', 'inventory.costs.view'],
        purchasingFeature: 'imports_landed_cost',
    },
    {
        key: 'purchasing-dropship',
        label: 'Drop-ship not yet billed',
        group: 'Purchasing',
        href: () => dropshipDeliveries().url,
        icon: 'dropship',
        permission: 'purchasing.orders.view',
        purchasingFeature: 'dropship',
    },
    {
        key: 'purchasing-subcontractors',
        label: 'At subcontractors',
        group: 'Purchasing',
        href: () => subcontractors().url,
        icon: 'subcontractors',
        permission: 'purchasing.orders.view',
        purchasingFeature: 'subcontracting',
    },
    {
        key: 'purchasing-approvals',
        label: 'Approvals',
        group: 'Purchasing',
        href: () => approvals().url,
        icon: 'inbox',
        permission: [
            'purchasing.requests.approve',
            'purchasing.orders.approve',
            'purchasing.returns.manage',
        ],
    },
    {
        key: 'purchasing-settings',
        label: 'Purchasing settings',
        group: 'Settings',
        href: () => purchasingSettings().url,
        icon: 'settings',
        permission: 'purchasing.settings.manage',
    },
    {
        key: 'settings-departments',
        label: 'Department heads & routing',
        group: 'Settings',
        href: () => departments().url,
        icon: 'departments',
        permission: 'settings.departments.manage',
    },
];

export const purchasingNavIconPaths: Record<PurchasingNavIcon, string[]> = {
    requests: ['M7 3h8l4 4v14H7Z', 'M15 3v4h4', 'M10 12h6M10 16h6'],
    orders: ['M6 2h9l5 5v15H6Z', 'M14 2v6h6', 'M9 13h7M9 17h7M9 9h2'],
    suppliers: [
        'M3 21V8l6-4 6 4v13',
        'M15 21V11h6v10',
        'M2 21h20M7 10h4M7 14h4M7 18h4',
    ],
    inbox: ['M4 4h16v12H4Z', 'M8 20h8M12 16v4', 'm9 10 2 2 4-4'],
    invoices: ['M6 2h12v20l-3-2-3 2-3-2-3 2Z', 'M9 7h6M9 11h6M9 15h4'],
    exceptions: ['M12 3 2 20h20Z', 'M12 10v4M12 17h.01'],
    memos: ['M5 3h14v18H5Z', 'M9 8h6M9 12h6', 'M9 16h3'],
    returns: ['M9 14 4 9l5-5', 'M4 9h10a6 6 0 0 1 0 12h-3'],
    rfqs: ['M4 4h16v16H4Z', 'M8 9h8M8 13h8M8 17h4'],
    agreements: ['M6 2h9l5 5v15H6Z', 'M14 2v6h6', 'm9 15 2 2 4-4'],
    shipments: [
        'M2 7h11v9H2Z',
        'M13 10h4l3 3v3h-7',
        'M6 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z',
        'M16 19a1.5 1.5 0 1 0 0-3 1.5 1.5 0 0 0 0 3Z',
    ],
    dropship: [
        'M3 7h10v8H3Z',
        'M13 10h4l3 3v2h-7',
        'M15 4l3 3-3 3',
        'M18 7h-6',
    ],
    subcontractors: ['M3 21V9l5-3v4l5-3v4l5-3v13Z', 'M7 17h2M11 17h2M15 17h2'],
    departments: [
        'M9 7a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z',
        'M3 21v-2a6 6 0 0 1 12 0v2',
        'M16 3.5a3 3 0 0 1 0 5.8',
        'M21 21v-2a6 6 0 0 0-4-5.6',
    ],
};
