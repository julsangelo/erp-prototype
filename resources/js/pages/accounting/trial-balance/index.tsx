import { router } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { money } from '@/lib/inventory-format';
import { index } from '@/routes/accounting/trial-balance';

type Row = {
    code: string;
    name: string;
    type: string;
    debit: string;
    credit: string;
};

export default function TrialBalance({
    asOf,
    rows,
    totals,
    closedUntil,
    accountCount,
}: {
    asOf: string;
    rows: Row[];
    totals: { debit: string; credit: string };
    closedUntil: string | null;
    accountCount: number;
}) {
    return (
        <AppLayout
            title="Trial balance"
            breadcrumbs={[{ label: 'Accounting' }, { label: 'Trial balance' }]}
        >
            <PageHeader
                title="Trial balance"
                subtitle={`Postings through ${asOf}. Debit and credit balances should agree.`}
                actions={
                    <div className="flex items-end gap-2">
                        <div className="grid gap-1.5">
                            <Label htmlFor="as-of">As of</Label>
                            <Input
                                id="as-of"
                                type="date"
                                value={asOf}
                                onChange={(event) =>
                                    router.get(
                                        index({
                                            query: {
                                                as_of: event.target.value,
                                            },
                                        }).url,
                                    )
                                }
                            />
                        </div>
                        <Button
                            variant="secondary"
                            onClick={() => window.print()}
                        >
                            Print
                        </Button>
                    </div>
                }
            />
            {closedUntil && (
                <p className="mb-4 rounded-md border border-border bg-muted/40 p-3 text-sm">
                    Books are closed through {closedUntil}. New postings dated
                    on or before that date are blocked.
                </p>
            )}
            <div className="overflow-x-auto rounded-md border border-border">
                <Table>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead>Account</TableHead>
                            <TableHead>Type</TableHead>
                            <TableHead className="text-right">
                                Debit balance
                            </TableHead>
                            <TableHead className="text-right">
                                Credit balance
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {rows.map((row) => (
                            <TableRow key={row.code}>
                                <TableCell>
                                    <span className="mr-2 font-mono text-xs">
                                        {row.code}
                                    </span>
                                    {row.name}
                                </TableCell>
                                <TableCell>{row.type}</TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {Number(row.debit) ? money(row.debit) : '—'}
                                </TableCell>
                                <TableCell className="text-right tabular-nums">
                                    {Number(row.credit)
                                        ? money(row.credit)
                                        : '—'}
                                </TableCell>
                            </TableRow>
                        ))}
                        <TableRow className="border-t-2 font-semibold">
                            <TableCell colSpan={2}>
                                Total ({accountCount} accounts)
                            </TableCell>
                            <TableCell className="text-right tabular-nums">
                                {money(totals.debit)}
                            </TableCell>
                            <TableCell className="text-right tabular-nums">
                                {money(totals.credit)}
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
        </AppLayout>
    );
}
