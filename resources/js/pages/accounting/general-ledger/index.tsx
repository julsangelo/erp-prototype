import { router } from '@inertiajs/react';
import { PageHeader, PageNav, SelectBox } from '@/components/inventory/shared';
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
import { index } from '@/routes/accounting/general-ledger';
import type { Paginator } from '@/types/inventory';

type Line = {
    id: number;
    date: string;
    journal_id: number;
    source: string;
    memo: string | null;
    debit: string;
    credit: string;
};

export default function GeneralLedger({
    filters,
    accounts,
    account,
    opening,
    period,
    lines,
}: {
    filters: { account_id: number; from: string; to: string };
    accounts: { value: string; label: string }[];
    account: { id: number; code: string; name: string } | null;
    opening: { debit: string | null; credit: string | null };
    period: { debit: string; credit: string } | null;
    lines: Paginator<Line> | null;
}) {
    function filter(next: Partial<typeof filters>) {
        router.get(
            index({
                query: {
                    ...filters,
                    ...next,
                    account_id:
                        (next.account_id ?? filters.account_id) || undefined,
                },
            }).url,
        );
    }

    const openingNet = Number(opening.debit ?? 0) - Number(opening.credit ?? 0);
    const periodNet = Number(period?.debit ?? 0) - Number(period?.credit ?? 0);

    return (
        <AppLayout
            title="General ledger"
            breadcrumbs={[{ label: 'Accounting' }, { label: 'General ledger' }]}
        >
            <PageHeader
                title="General ledger"
                subtitle="Posted GL activity by account and date range."
            />
            <form
                className="mb-5 grid gap-3 rounded-md border border-border p-4 md:grid-cols-[minmax(220px,1fr)_180px_180px_auto] md:items-end"
                onSubmit={(event) => {
                    event.preventDefault();
                    filter({});
                }}
            >
                <div className="grid gap-1.5">
                    <Label htmlFor="account">Account</Label>
                    <SelectBox
                        id="account"
                        value={String(filters.account_id || '')}
                        onChange={(value) =>
                            filter({ account_id: Number(value) })
                        }
                        options={accounts}
                        placeholder="Select account"
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="from">From</Label>
                    <Input
                        id="from"
                        type="date"
                        value={filters.from}
                        onChange={(event) =>
                            filter({ from: event.target.value })
                        }
                    />
                </div>
                <div className="grid gap-1.5">
                    <Label htmlFor="to">To</Label>
                    <Input
                        id="to"
                        type="date"
                        value={filters.to}
                        onChange={(event) => filter({ to: event.target.value })}
                    />
                </div>
                <Button type="submit" variant="secondary">
                    Apply
                </Button>
            </form>
            {account && lines && period ? (
                <>
                    <div className="mb-4 grid gap-3 text-sm md:grid-cols-3">
                        <div className="rounded-md border p-3">
                            <div className="text-muted-foreground">
                                Opening balance
                            </div>
                            <div className="font-medium">
                                {money(Math.abs(openingNet).toFixed(2))}{' '}
                                {openingNet < 0 ? 'Cr' : 'Dr'}
                            </div>
                        </div>
                        <div className="rounded-md border p-3">
                            <div className="text-muted-foreground">
                                Period debits / credits
                            </div>
                            <div className="font-medium">
                                {money(period.debit)} / {money(period.credit)}
                            </div>
                        </div>
                        <div className="rounded-md border p-3">
                            <div className="text-muted-foreground">
                                Closing balance
                            </div>
                            <div className="font-medium">
                                {money(
                                    Math.abs(openingNet + periodNet).toFixed(2),
                                )}{' '}
                                {openingNet + periodNet < 0 ? 'Cr' : 'Dr'}
                            </div>
                        </div>
                    </div>
                    <div className="overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead>Date</TableHead>
                                    <TableHead>Journal</TableHead>
                                    <TableHead>Source / memo</TableHead>
                                    <TableHead className="text-right">
                                        Debit
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Credit
                                    </TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {lines.data.map((line) => (
                                    <TableRow key={line.id}>
                                        <TableCell>{line.date}</TableCell>
                                        <TableCell className="font-mono">
                                            GL-{line.journal_id}
                                        </TableCell>
                                        <TableCell>
                                            {line.source}
                                            {line.memo ? (
                                                <div className="text-xs text-muted-foreground">
                                                    {line.memo}
                                                </div>
                                            ) : null}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {Number(line.debit)
                                                ? money(line.debit)
                                                : '—'}
                                        </TableCell>
                                        <TableCell className="text-right tabular-nums">
                                            {Number(line.credit)
                                                ? money(line.credit)
                                                : '—'}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {lines.data.length === 0 && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={5}
                                            className="py-8 text-center text-muted-foreground"
                                        >
                                            No posted activity for this account
                                            and period.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                    </div>
                    <PageNav
                        data={lines}
                        noun="GL lines"
                        href={(page) =>
                            index({ query: { ...filters, page } }).url
                        }
                    />
                </>
            ) : (
                <div className="rounded-md border border-dashed p-8 text-center text-sm text-muted-foreground">
                    Choose an account to view its posted ledger activity.
                </div>
            )}
        </AppLayout>
    );
}
