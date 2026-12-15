import { useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import {
    FieldError,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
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
import { store } from '@/routes/accounting/opening-balances';

type Entry = {
    account_id: string;
    debit: string;
    credit: string;
    memo: string;
};

export default function OpeningBalances({
    accounts,
    posted,
    closedUntil,
    today,
    enabled,
}: {
    accounts: { value: string; label: string }[];
    posted: boolean;
    closedUntil: string | null;
    today: string;
    enabled: boolean;
}) {
    const form = useForm({
        date: today,
        entries: [
            { account_id: '', debit: '', credit: '', memo: '' },
        ] as Entry[],
    });
    const errors = form.errors as Record<string, string | undefined>;
    function submit(event?: SubmitEvent<HTMLFormElement>) {
        event?.preventDefault();
        form.post(store().url, {
            preserveScroll: true,
            onSuccess: () => form.reset(),
        });
    }
    function updateRow(index: number, patch: Partial<Entry>) {
        form.setData(
            'entries',
            form.data.entries.map((row, i) =>
                i === index ? { ...row, ...patch } : row,
            ),
        );
    }

    return (
        <AppLayout
            title="GL opening balances"
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'GL opening balances' },
            ]}
        >
            <PageHeader
                title="GL opening balances"
                subtitle="Enter the balances from your previous books once, as a balanced opening journal."
            />
            {closedUntil && (
                <p className="mb-4 rounded-md border p-3 text-sm">
                    Books are closed through {closedUntil}; the opening date
                    must be later.
                </p>
            )}
            {!enabled ? (
                <div className="rounded-md border border-border p-6 text-sm">
                    Switch to the built-in general ledger in Accounting settings
                    before posting GL opening balances.
                </div>
            ) : posted ? (
                <div className="rounded-md border border-border p-6 text-sm">
                    Opening balances have already been posted. Use a correcting
                    journal for changes.
                </div>
            ) : (
                <form onSubmit={submit} noValidate className="grid gap-5">
                    <div className="grid max-w-xs gap-1.5">
                        <Label htmlFor="opening-date">Opening date</Label>
                        <Input
                            id="opening-date"
                            type="date"
                            value={form.data.date}
                            onChange={(event) =>
                                form.setData('date', event.target.value)
                            }
                            aria-invalid={Boolean(errors.date)}
                        />
                        <FieldError message={errors.date} />
                    </div>
                    <FieldError message={errors.entries} />
                    <div className="overflow-x-auto rounded-md border border-border">
                        <Table>
                            <TableHeader className="bg-muted/60">
                                <TableRow>
                                    <TableHead>Account</TableHead>
                                    <TableHead className="text-right">
                                        Debit
                                    </TableHead>
                                    <TableHead className="text-right">
                                        Credit
                                    </TableHead>
                                    <TableHead>Memo</TableHead>
                                    <TableHead />
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {form.data.entries.map((row, i) => (
                                    <TableRow key={i}>
                                        <TableCell className="min-w-64">
                                            <SelectBox
                                                value={row.account_id}
                                                onChange={(value) =>
                                                    updateRow(i, {
                                                        account_id: value,
                                                    })
                                                }
                                                options={accounts}
                                                placeholder="Select account"
                                                invalid={Boolean(
                                                    errors[
                                                        `entries.${i}.account_id`
                                                    ],
                                                )}
                                            />
                                            <FieldError
                                                message={
                                                    errors[
                                                        `entries.${i}.account_id`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="min-w-36">
                                            <Input
                                                aria-label={`Debit row ${i + 1}`}
                                                inputMode="decimal"
                                                value={row.debit}
                                                onChange={(event) =>
                                                    updateRow(i, {
                                                        debit: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                            <FieldError
                                                message={
                                                    errors[`entries.${i}.debit`]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="min-w-36">
                                            <Input
                                                aria-label={`Credit row ${i + 1}`}
                                                inputMode="decimal"
                                                value={row.credit}
                                                onChange={(event) =>
                                                    updateRow(i, {
                                                        credit: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                            <FieldError
                                                message={
                                                    errors[
                                                        `entries.${i}.credit`
                                                    ]
                                                }
                                            />
                                        </TableCell>
                                        <TableCell className="min-w-48">
                                            <Input
                                                aria-label={`Memo row ${i + 1}`}
                                                value={row.memo}
                                                onChange={(event) =>
                                                    updateRow(i, {
                                                        memo: event.target
                                                            .value,
                                                    })
                                                }
                                            />
                                        </TableCell>
                                        <TableCell>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="ghost"
                                                disabled={
                                                    form.data.entries.length ===
                                                    1
                                                }
                                                onClick={() =>
                                                    form.setData(
                                                        'entries',
                                                        form.data.entries.filter(
                                                            (_, index) =>
                                                                index !== i,
                                                        ),
                                                    )
                                                }
                                            >
                                                Remove
                                            </Button>
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={() =>
                                form.setData('entries', [
                                    ...form.data.entries,
                                    {
                                        account_id: '',
                                        debit: '',
                                        credit: '',
                                        memo: '',
                                    },
                                ])
                            }
                        >
                            Add account
                        </Button>
                        <Button disabled={form.processing}>
                            {form.processing
                                ? 'Posting…'
                                : 'Post opening balances'}
                        </Button>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        The difference is posted to Opening balance equity
                        (3900). The system refuses a second opening journal.
                    </p>
                </form>
            )}
        </AppLayout>
    );
}
