import { Link, router } from '@inertiajs/react';
import {
    cleanQuery,
    Kpi,
    numCell,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { exportXlsx, index } from '@/routes/accounting/ledger';
import { index as trialBalance } from '@/routes/accounting/trial-balance';

type Balance = { amount: string; side: 'Dr' | 'Cr' | '' };

type Line = {
    id: number;
    date: string;
    journal: string;
    source: { label: string; href: string | null };
    memo: string | null;
    debit: string;
    credit: string;
    balance: Balance;
};

type Filters = { account: number | null; from: string; to: string };

const NONE = '__none';

function show(balance: Balance) {
    return balance.side === '' ? '0.00' : balance.amount + ' ' + balance.side;
}

export default function GeneralLedger({
    filters,
    accounts,
    account,
    periods,
    ledger,
}: {
    filters: Filters;
    accounts: { id: number; code: string; name: string }[];
    account: {
        id: number;
        code: string;
        name: string;
        type: string;
        normal: string;
    } | null;
    periods: { value: string; label: string; from: string; to: string }[];
    ledger: {
        opening: Balance;
        closing: Balance;
        debit: string;
        credit: string;
        lines: Line[];
        truncated: boolean;
        limit: number;
    } | null;
}) {
    const query = (patch: Partial<Filters>) => {
        const next = { ...filters, ...patch };

        return cleanQuery({
            account: next.account,
            from: next.from,
            to: next.to,
        });
    };
    const go = (patch: Partial<Filters>) =>
        router.get(
            index({ query: query(patch) }).url,
            {},
            { preserveScroll: true },
        );
    const period =
        periods.find(
            (option) =>
                option.from === filters.from && option.to === filters.to,
        )?.value ?? NONE;

    return (
        <AppLayout
            title="General ledger"
            breadcrumbs={[{ label: 'Accounting' }, { label: 'General ledger' }]}
        >
            <PageHeader
                title="General ledger"
                subtitle="Posted lines of one account with a running balance. Pending journal entries are not included."
                actions={
                    account && (
                        <Button size="sm" variant="outline" asChild>
                            <a href={exportXlsx({ query: query({}) }).url}>
                                Export .xlsx
                            </a>
                        </Button>
                    )
                }
            />
            <div className="flex flex-wrap items-end gap-3">
                <div className="grid gap-1.5 text-xs text-muted-foreground">
                    <span>Account</span>
                    <SelectBox
                        label="Account"
                        className="h-9 w-80"
                        value={filters.account ? String(filters.account) : NONE}
                        onChange={(value) =>
                            go({
                                account: value === NONE ? null : Number(value),
                            })
                        }
                        options={[
                            { value: NONE, label: 'Choose an account' },
                            ...accounts.map((option) => ({
                                value: String(option.id),
                                label: option.code + ' · ' + option.name,
                            })),
                        ]}
                    />
                </div>
                <div className="grid gap-1.5 text-xs text-muted-foreground">
                    <span>Period</span>
                    <SelectBox
                        label="Period"
                        className="h-9 w-44"
                        value={period}
                        onChange={(value) => {
                            const picked = periods.find(
                                (option) => option.value === value,
                            );

                            if (picked) {
                                go({ from: picked.from, to: picked.to });
                            }
                        }}
                        options={[
                            ...(period === NONE
                                ? [{ value: NONE, label: 'Custom dates' }]
                                : []),
                            ...periods.map((option) => ({
                                value: option.value,
                                label: option.label,
                            })),
                        ]}
                    />
                </div>
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    From
                    <Input
                        type="date"
                        className="h-9 w-40"
                        value={filters.from}
                        onChange={(event) => go({ from: event.target.value })}
                    />
                </label>
                <label className="grid gap-1.5 text-xs text-muted-foreground">
                    To
                    <Input
                        type="date"
                        className="h-9 w-40"
                        value={filters.to}
                        onChange={(event) => go({ to: event.target.value })}
                    />
                </label>
                <Link
                    href={trialBalance({ query: { as_of: filters.to } }).url}
                    className="pb-2 text-sm underline underline-offset-4"
                >
                    Trial balance as of {filters.to}
                </Link>
            </div>

            {!account || !ledger ? (
                <p className="rounded-md border border-dashed border-border p-8 text-center text-sm text-muted-foreground">
                    Choose an account to see its posted lines.
                </p>
            ) : (
                <>
                    <div className="grid gap-3 sm:grid-cols-4">
                        <Kpi
                            label="Opening balance"
                            value={'₱' + show(ledger.opening)}
                            note={'before ' + filters.from}
                        />
                        <Kpi label="Debits" value={'₱' + ledger.debit} />
                        <Kpi label="Credits" value={'₱' + ledger.credit} />
                        <Kpi
                            label="Closing balance"
                            value={'₱' + show(ledger.closing)}
                            note={
                                account.type +
                                ' · normal balance ' +
                                account.normal
                            }
                        />
                    </div>
                    <div className="min-w-0 rounded-md border border-border">
                        <Table>
                            <caption className="sr-only">
                                Posted lines of {account.code} {account.name}
                            </caption>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead scope="col">Date</TableHead>
                                    <TableHead scope="col">Journal</TableHead>
                                    <TableHead scope="col">Source</TableHead>
                                    <TableHead scope="col">Memo</TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Debit (₱)
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Credit (₱)
                                    </TableHead>
                                    <TableHead scope="col" className={numCell}>
                                        Balance (₱)
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                <TableRow className="bg-muted/30">
                                    <TableCell
                                        colSpan={6}
                                        className="font-medium"
                                    >
                                        Opening balance
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {show(ledger.opening)}
                                    </TableCell>
                                </TableRow>
                                {ledger.lines.map((line) => (
                                    <TableRow key={line.id}>
                                        <TableCell className="whitespace-nowrap">
                                            {line.date}
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {line.journal}
                                        </TableCell>
                                        <TableCell className="font-mono text-xs">
                                            {line.source.href ? (
                                                <Link
                                                    href={line.source.href}
                                                    className="underline-offset-4 hover:underline"
                                                >
                                                    {line.source.label}
                                                </Link>
                                            ) : (
                                                line.source.label
                                            )}
                                        </TableCell>
                                        <TableCell className="text-muted-foreground">
                                            {line.memo}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {line.debit}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {line.credit}
                                        </TableCell>
                                        <TableCell className={numCell}>
                                            {show(line.balance)}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {ledger.lines.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={7}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No posted lines in this period.
                                        </TableCell>
                                    </TableRow>
                                )}
                                <TableRow className="bg-muted/30 font-medium">
                                    <TableCell colSpan={4}>
                                        Closing balance
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {ledger.debit}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {ledger.credit}
                                    </TableCell>
                                    <TableCell className={numCell}>
                                        {show(ledger.closing)}
                                    </TableCell>
                                </TableRow>
                            </TableBody>
                        </Table>
                    </div>
                    {ledger.truncated && (
                        <p className="text-sm text-muted-foreground">
                            Showing the first {ledger.limit} lines. Narrow the
                            period or export .xlsx for every line; the closing
                            balance covers the whole period.
                        </p>
                    )}
                </>
            )}
        </AppLayout>
    );
}
