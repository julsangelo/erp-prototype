import { Link, router } from '@inertiajs/react';
import { numCell, PageHeader } from '@/components/inventory/shared';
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
import { cn } from '@/lib/utils';
import { index as journalEntries } from '@/routes/accounting/journals';
import { index as ledger } from '@/routes/accounting/ledger';
import { exportXlsx, index } from '@/routes/accounting/trial-balance';

type Row = {
    id: number;
    code: string;
    name: string;
    depth: number;
    is_header: boolean;
    debit: string;
    credit: string;
};

export default function TrialBalance({
    asOf,
    monthStart,
    rows,
    totals,
    pending,
}: {
    asOf: string;
    monthStart: string;
    rows: Row[];
    totals: {
        debit: string;
        credit: string;
        difference: string;
        balanced: boolean;
    };
    pending: number;
}) {
    return (
        <AppLayout
            title="Trial balance"
            breadcrumbs={[{ label: 'Accounting' }, { label: 'Trial balance' }]}
        >
            <PageHeader
                title="Trial balance"
                subtitle={
                    'Balance of every account with posted lines, as of ' +
                    asOf +
                    '. Headers show the subtotal of their accounts.'
                }
                actions={
                    <Button size="sm" variant="outline" asChild>
                        <a href={exportXlsx({ query: { as_of: asOf } }).url}>
                            Export .xlsx
                        </a>
                    </Button>
                }
            />
            {pending > 0 && (
                <p
                    role="status"
                    className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-200"
                >
                    {pending} {pending === 1 ? 'entry is' : 'entries are'}{' '}
                    pending and not in these figures.{' '}
                    <Link
                        href={
                            journalEntries({
                                query: { status: 'pending', to: asOf },
                            }).url
                        }
                        className="underline underline-offset-4"
                    >
                        Open journal entries
                    </Link>
                </p>
            )}
            <label className="grid w-fit gap-1.5 text-xs text-muted-foreground">
                As of
                <Input
                    type="date"
                    className="h-9 w-44"
                    value={asOf}
                    onChange={(event) =>
                        event.target.value &&
                        router.get(
                            index({ query: { as_of: event.target.value } }).url,
                        )
                    }
                />
            </label>
            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <caption className="sr-only">
                        Trial balance as of {asOf}
                    </caption>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Code</TableHead>
                            <TableHead scope="col">Account</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Debit (₱)
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Credit (₱)
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow
                                key={row.id}
                                className={cn(
                                    row.is_header && 'bg-muted/30 font-medium',
                                )}
                            >
                                <TableCell className="font-mono text-xs">
                                    {row.code}
                                </TableCell>
                                <TableCell>
                                    <span
                                        style={{ paddingLeft: row.depth * 16 }}
                                    >
                                        {row.is_header ? (
                                            row.name
                                        ) : (
                                            <Link
                                                href={
                                                    ledger({
                                                        query: {
                                                            account: row.id,
                                                            from: monthStart,
                                                            to: asOf,
                                                        },
                                                    }).url
                                                }
                                                className="underline-offset-4 hover:underline"
                                            >
                                                {row.name}
                                            </Link>
                                        )}
                                    </span>
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.debit}
                                </TableCell>
                                <TableCell className={numCell}>
                                    {row.credit}
                                </TableCell>
                            </TableRow>
                        ))}
                        {rows.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    Nothing is posted to the general ledger up
                                    to this date.
                                </TableCell>
                            </TableRow>
                        )}
                        <TableRow className="border-t-2 font-semibold">
                            <TableCell colSpan={2}>Total</TableCell>
                            <TableCell className={numCell}>
                                {totals.debit}
                            </TableCell>
                            <TableCell className={numCell}>
                                {totals.credit}
                            </TableCell>
                        </TableRow>
                        <TableRow
                            className={cn(
                                'font-semibold',
                                !totals.balanced && 'text-destructive',
                            )}
                        >
                            <TableCell colSpan={2}>Difference</TableCell>
                            <TableCell colSpan={2} className={numCell}>
                                {totals.difference}
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
        </AppLayout>
    );
}
