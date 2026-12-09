import type { NavItem } from '@/lib/navigation';
import { index as chartOfAccounts } from '@/routes/accounting/accounts';
import { index as generalLedger } from '@/routes/accounting/ledger';
import { index as accountMapping } from '@/routes/accounting/mapping';
import { index as openingBalances } from '@/routes/accounting/opening-balances';
import { edit as accountingSettings } from '@/routes/accounting/settings';
import { index as trialBalance } from '@/routes/accounting/trial-balance';

export type AccountingNavIcon =
    | 'chart'
    | 'mapping'
    | 'ledger-settings'
    | 'general-ledger'
    | 'trial-balance'
    | 'opening-balances';

export const accountingNavItems: NavItem[] = [
    {
        key: 'coa',
        label: 'Chart of accounts',
        group: 'Accounting',
        href: () => chartOfAccounts().url,
        icon: 'chart',
        permission: 'accounting.ledger.view',
    },
    {
        key: 'acctmap',
        label: 'Account mapping',
        group: 'Accounting',
        href: () => accountMapping().url,
        icon: 'mapping',
        permission: 'accounting.ledger.view',
    },
    {
        key: 'gl',
        label: 'General ledger',
        group: 'Accounting',
        href: () => generalLedger().url,
        icon: 'general-ledger',
        permission: 'accounting.ledger.view',
    },
    {
        key: 'tb',
        label: 'Trial balance',
        group: 'Accounting',
        href: () => trialBalance().url,
        icon: 'trial-balance',
        permission: 'accounting.ledger.view',
    },
    {
        key: 'glob',
        label: 'GL opening balances',
        group: 'Accounting',
        href: () => openingBalances().url,
        icon: 'opening-balances',
        permission: ['accounting.journals.create', 'accounting.journals.post'],
    },
    {
        key: 'accsettings',
        label: 'Accounting settings',
        group: 'Settings',
        href: () => accountingSettings().url,
        icon: 'ledger-settings',
        permission: 'accounting.settings.manage',
    },
];

export const accountingNavIconPaths: Record<AccountingNavIcon, string[]> = {
    chart: ['M4 4h16v16H4Z', 'M4 9h16M9 9v11', 'M12 13h5M12 16h5'],
    mapping: ['M6 6h4v4H6ZM14 14h4v4h-4Z', 'M10 8h3a1 1 0 0 1 1 1v5'],
    'ledger-settings': [
        'M5 3h11a2 2 0 0 1 2 2v6M5 3v18h7',
        'M8 8h6M8 12h4',
        'M18 15a2 2 0 1 0 0 4 2 2 0 0 0 0-4ZM18 13v2M18 19v2M15.5 17h-1.5M22 17h-1.5',
    ],
    'general-ledger': ['M5 3h14v18H5Z', 'M9 3v18', 'M12 8h4M12 12h4M12 16h4'],
    'trial-balance': [
        'M12 4v16',
        'M5 8h14',
        'M5 8l-2 6h4ZM19 8l-2 6h4Z',
        'M8 20h8',
    ],
    'opening-balances': ['M4 5h16v14H4Z', 'M4 10h16', 'M9 14h6', 'M12 12v4'],
};
