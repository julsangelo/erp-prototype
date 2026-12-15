import type { NavItem } from '@/lib/navigation';
import { index as chartOfAccounts } from '@/routes/accounting/accounts';
import { index as accountMapping } from '@/routes/accounting/mapping';
import { edit as accountingSettings } from '@/routes/accounting/settings';
import { index as generalLedger } from '@/routes/accounting/general-ledger';
import { index as trialBalance } from '@/routes/accounting/trial-balance';
import { index as openingBalances } from '@/routes/accounting/opening-balances';

export type AccountingNavIcon = 'chart' | 'mapping' | 'ledger-settings';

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
        key: 'generalledger',
        label: 'General ledger',
        group: 'Accounting',
        href: () => generalLedger().url,
        icon: 'chart',
        permission: 'accounting.ledger.view',
    },
    {
        key: 'trialbalance',
        label: 'Trial balance',
        group: 'Accounting',
        href: () => trialBalance().url,
        icon: 'chart',
        permission: 'accounting.ledger.view',
    },
    {
        key: 'openingbalances',
        label: 'GL opening balances',
        group: 'Accounting',
        href: () => openingBalances().url,
        icon: 'chart',
        permission: 'accounting.journals.post',
    },
    {
        key: 'manualjournals',
        label: 'Manual journals',
        group: 'Accounting',
        href: () => '/accounting/manual-journals',
        icon: 'chart',
        permission: 'accounting.journals.post',
    },
    {
        key: 'financialstatements',
        label: 'Financial statements',
        group: 'Accounting',
        href: () => '/accounting/financial-statements',
        icon: 'chart',
        permission: 'accounting.ledger.view',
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
};
