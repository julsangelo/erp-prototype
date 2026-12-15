import { router, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { FieldError, PageHeader } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';

type StatementRow = {
    code: string;
    name: string;
    type?: string;
    amount: string;
};

function Money({ value }: { value: string }) {
    return (
        <span className="tabular-nums">
            {Number(value).toLocaleString(undefined, {
                minimumFractionDigits: 2,
                maximumFractionDigits: 2,
            })}
        </span>
    );
}

function Rows({ rows }: { rows: StatementRow[] }) {
    return (
        <tbody>
            {rows.length === 0 ? (
                <tr>
                    <td
                        colSpan={3}
                        className="p-4 text-sm text-muted-foreground"
                    >
                        No activity in this period.
                    </td>
                </tr>
            ) : (
                rows.map((row, index) => (
                    <tr key={`${row.code}-${index}`} className="border-t">
                        <td className="p-3 font-mono text-xs">{row.code}</td>
                        <td className="p-3">
                            {row.name}
                            {row.type ? (
                                <span className="ml-2 text-xs text-muted-foreground">
                                    {row.type}
                                </span>
                            ) : null}
                        </td>
                        <td className="p-3 text-right">
                            <Money value={row.amount} />
                        </td>
                    </tr>
                ))
            )}
        </tbody>
    );
}

export default function FinancialStatements({
    from,
    to,
    asOf,
    closeDate,
    incomeStatement,
    balanceSheet,
    closedUntil,
    enabled,
}: {
    from: string;
    to: string;
    asOf: string;
    closeDate: string;
    incomeStatement: {
        rows: StatementRow[];
        income: string;
        costs: string;
        expenses: string;
        net: string;
    };
    balanceSheet: {
        groups: Record<'assets' | 'liabilities' | 'equity', StatementRow[]>;
        totals: Record<'assets' | 'liabilities' | 'equity', string>;
        currentEarnings: string;
    };
    closedUntil: string | null;
    enabled: boolean;
}) {
    const closeForm = useForm({ date: closeDate });
    const closeErrors = closeForm.errors as Record<string, string | undefined>;
    function close(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        closeForm.post('/accounting/financial-statements/year-end-close', {
            preserveScroll: true,
        });
    }
    function filter(query: Record<string, string>) {
        router.get('/accounting/financial-statements', query, {
            preserveState: true,
            preserveScroll: true,
        });
    }
    const section = (title: string, rows: StatementRow[], total: string) => (
        <section className="grid gap-2">
            <h2 className="font-semibold">{title}</h2>
            <div className="overflow-x-auto rounded-md border">
                <table className="w-full text-sm">
                    <thead className="bg-muted/60 text-left">
                        <tr>
                            <th className="p-3">Code</th>
                            <th className="p-3">Account</th>
                            <th className="p-3 text-right">Balance</th>
                        </tr>
                    </thead>
                    <Rows rows={rows} />
                    <tfoot>
                        <tr className="border-t font-semibold">
                            <td colSpan={2} className="p-3">
                                Total {title}
                            </td>
                            <td className="p-3 text-right">
                                <Money value={total} />
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    );

    return (
        <AppLayout
            title="Financial statements"
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'Financial statements' },
            ]}
        >
            <PageHeader
                title="Financial statements"
                subtitle="Income statement and balance sheet from posted, immutable general-ledger lines."
            />
            {closedUntil && (
                <p className="mb-4 rounded-md border bg-muted/40 p-3 text-sm">
                    Books are closed through {closedUntil}.
                </p>
            )}
            {!enabled && (
                <p className="mb-4 rounded-md border p-3 text-sm">
                    Enable the built-in general ledger in Accounting settings to
                    use these statements and year-end close.
                </p>
            )}

            <div className="mb-6 grid gap-6 rounded-md border p-4 lg:grid-cols-2 print:hidden">
                <div className="grid gap-3">
                    <h2 className="font-semibold">Income statement period</h2>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="statement-from">From</Label>
                            <Input
                                id="statement-from"
                                type="date"
                                value={from}
                                onChange={(event) =>
                                    filter({
                                        from: event.target.value,
                                        to,
                                        as_of: asOf,
                                    })
                                }
                            />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="statement-to">To</Label>
                            <Input
                                id="statement-to"
                                type="date"
                                value={to}
                                onChange={(event) =>
                                    filter({
                                        from,
                                        to: event.target.value,
                                        as_of: asOf,
                                    })
                                }
                            />
                        </div>
                    </div>
                </div>
                <div className="grid gap-3">
                    <h2 className="font-semibold">Balance sheet date</h2>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="statement-as-of">As of</Label>
                            <Input
                                id="statement-as-of"
                                type="date"
                                value={asOf}
                                onChange={(event) =>
                                    filter({
                                        from,
                                        to,
                                        as_of: event.target.value,
                                    })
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
                </div>
            </div>

            <div className="grid gap-8">
                <section className="grid gap-3">
                    <div>
                        <h2 className="text-lg font-semibold">
                            Income statement
                        </h2>
                        <p className="text-sm text-muted-foreground">
                            {from} to {to}
                        </p>
                    </div>
                    <div className="overflow-x-auto rounded-md border">
                        <table className="w-full text-sm">
                            <thead className="bg-muted/60 text-left">
                                <tr>
                                    <th className="p-3">Code</th>
                                    <th className="p-3">Account</th>
                                    <th className="p-3 text-right">Amount</th>
                                </tr>
                            </thead>
                            <Rows rows={incomeStatement.rows} />
                            <tfoot className="border-t font-semibold">
                                <tr>
                                    <td colSpan={2} className="p-3">
                                        Income
                                    </td>
                                    <td className="p-3 text-right">
                                        <Money value={incomeStatement.income} />
                                    </td>
                                </tr>
                                <tr>
                                    <td colSpan={2} className="p-3">
                                        Cost of sales
                                    </td>
                                    <td className="p-3 text-right">
                                        <Money value={incomeStatement.costs} />
                                    </td>
                                </tr>
                                <tr>
                                    <td colSpan={2} className="p-3">
                                        Expenses
                                    </td>
                                    <td className="p-3 text-right">
                                        <Money
                                            value={incomeStatement.expenses}
                                        />
                                    </td>
                                </tr>
                                <tr className="border-t">
                                    <td colSpan={2} className="p-3">
                                        Net income
                                    </td>
                                    <td className="p-3 text-right">
                                        <Money value={incomeStatement.net} />
                                    </td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </section>
                {section(
                    'Assets',
                    balanceSheet.groups.assets,
                    balanceSheet.totals.assets,
                )}
                {section(
                    'Liabilities',
                    balanceSheet.groups.liabilities,
                    balanceSheet.totals.liabilities,
                )}
                {section(
                    'Equity',
                    balanceSheet.groups.equity,
                    balanceSheet.totals.equity,
                )}
            </div>

            {enabled && (
                <form
                    onSubmit={close}
                    noValidate
                    className="mt-8 grid gap-3 rounded-md border p-4 print:hidden"
                >
                    <div>
                        <h2 className="font-semibold">Year-end close</h2>
                        <p className="text-sm text-muted-foreground">
                            Closes the fiscal year into retained earnings and
                            advances the books-closed date.
                        </p>
                    </div>
                    <div className="flex flex-wrap items-end gap-3">
                        <div className="grid gap-1.5">
                            <Label htmlFor="close-date">Fiscal year end</Label>
                            <Input
                                id="close-date"
                                type="date"
                                value={closeForm.data.date}
                                onChange={(event) =>
                                    closeForm.setData(
                                        'date',
                                        event.target.value,
                                    )
                                }
                                aria-invalid={Boolean(closeErrors.date)}
                            />
                            <FieldError message={closeErrors.date} />
                        </div>
                        <Button type="submit" disabled={closeForm.processing}>
                            Close fiscal year
                        </Button>
                    </div>
                </form>
            )}
        </AppLayout>
    );
}
