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
import AppLayout from '@/layouts/app-layout';

type Entry = {
    account_id: string;
    debit: string;
    credit: string;
    memo: string;
};

export default function ManualJournals({
    accounts,
    today,
    closedUntil,
    enabled,
    recent,
}: {
    accounts: { value: string; label: string }[];
    today: string;
    closedUntil: string | null;
    enabled: boolean;
    recent: {
        number: string | null;
        date: string;
        description: string | null;
        total: string;
        line_count: number;
    }[];
}) {
    const form = useForm({
        date: today,
        description: '',
        entries: [
            { account_id: '', debit: '', credit: '', memo: '' },
            { account_id: '', debit: '', credit: '', memo: '' },
        ] as Entry[],
    });
    const errors = form.errors as Record<string, string | undefined>;
    const totals = form.data.entries.reduce(
        (sum, row) => ({
            debit: sum.debit + (Number(row.debit) || 0),
            credit: sum.credit + (Number(row.credit) || 0),
        }),
        { debit: 0, credit: 0 },
    );

    function updateRow(index: number, patch: Partial<Entry>) {
        form.setData(
            'entries',
            form.data.entries.map((row, i) =>
                i === index ? { ...row, ...patch } : row,
            ),
        );
    }
    function submit(event: SubmitEvent<HTMLFormElement>) {
        event.preventDefault();
        form.post('/accounting/manual-journals', { preserveScroll: true });
    }

    return (
        <AppLayout
            title="Manual journals"
            breadcrumbs={[
                { label: 'Accounting' },
                { label: 'Manual journals' },
            ]}
        >
            <PageHeader
                title="Manual journals"
                subtitle="Post balanced adjustments directly to the general ledger. Posted lines are immutable."
            />
            {closedUntil && (
                <p className="mb-4 rounded-md border p-3 text-sm">
                    Books are closed through {closedUntil}; choose a later date.
                </p>
            )}
            {!enabled ? (
                <div className="rounded-md border p-6 text-sm">
                    Switch to the built-in general ledger in Accounting settings
                    before posting manual journals.
                </div>
            ) : (
                <form onSubmit={submit} noValidate className="grid gap-5">
                    <FieldError message={errors.entries} />
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="grid max-w-xs gap-1.5">
                            <Label htmlFor="manual-date">Journal date</Label>
                            <Input
                                id="manual-date"
                                type="date"
                                value={form.data.date}
                                onChange={(event) =>
                                    form.setData('date', event.target.value)
                                }
                                aria-invalid={Boolean(errors.date)}
                            />
                            <FieldError message={errors.date} />
                        </div>
                        <div className="grid gap-1.5">
                            <Label htmlFor="manual-description">
                                Description
                            </Label>
                            <Input
                                id="manual-description"
                                value={form.data.description}
                                onChange={(event) =>
                                    form.setData(
                                        'description',
                                        event.target.value,
                                    )
                                }
                                aria-invalid={Boolean(errors.description)}
                            />
                            <FieldError message={errors.description} />
                        </div>
                    </div>
                    <div className="grid gap-3">
                        {form.data.entries.map((row, index) => (
                            <div
                                key={index}
                                className="grid gap-3 rounded-md border p-3 sm:grid-cols-2 xl:grid-cols-[minmax(15rem,2fr)_1fr_1fr_2fr_auto]"
                            >
                                <div className="grid gap-1.5">
                                    <Label>Account</Label>
                                    <SelectBox
                                        value={row.account_id}
                                        onChange={(value) =>
                                            updateRow(index, {
                                                account_id: value,
                                            })
                                        }
                                        options={accounts}
                                        placeholder="Select account"
                                        invalid={Boolean(
                                            errors[
                                                `entries.${index}.account_id`
                                            ],
                                        )}
                                    />
                                    <FieldError
                                        message={
                                            errors[
                                                `entries.${index}.account_id`
                                            ]
                                        }
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Debit</Label>
                                    <Input
                                        inputMode="decimal"
                                        value={row.debit}
                                        onChange={(event) =>
                                            updateRow(index, {
                                                debit: event.target.value,
                                            })
                                        }
                                        aria-invalid={Boolean(
                                            errors[`entries.${index}.debit`],
                                        )}
                                    />
                                    <FieldError
                                        message={
                                            errors[`entries.${index}.debit`]
                                        }
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Credit</Label>
                                    <Input
                                        inputMode="decimal"
                                        value={row.credit}
                                        onChange={(event) =>
                                            updateRow(index, {
                                                credit: event.target.value,
                                            })
                                        }
                                        aria-invalid={Boolean(
                                            errors[`entries.${index}.credit`],
                                        )}
                                    />
                                    <FieldError
                                        message={
                                            errors[`entries.${index}.credit`]
                                        }
                                    />
                                </div>
                                <div className="grid gap-1.5">
                                    <Label>Line memo</Label>
                                    <Input
                                        value={row.memo}
                                        onChange={(event) =>
                                            updateRow(index, {
                                                memo: event.target.value,
                                            })
                                        }
                                    />
                                </div>
                                <div className="flex items-end">
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={form.data.entries.length <= 2}
                                        onClick={() =>
                                            form.setData(
                                                'entries',
                                                form.data.entries.filter(
                                                    (_, i) => i !== index,
                                                ),
                                            )
                                        }
                                    >
                                        Remove
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border p-3 text-sm">
                        <span>
                            Debits {totals.debit.toFixed(2)} · Credits{' '}
                            {totals.credit.toFixed(2)}
                            {Math.abs(totals.debit - totals.credit) < 0.005
                                ? ' · Balanced'
                                : ' · Out of balance'}
                        </span>
                        <div className="flex gap-2">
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
                                Add line
                            </Button>
                            <Button type="submit" disabled={form.processing}>
                                Post journal
                            </Button>
                        </div>
                    </div>
                </form>
            )}
            <section className="mt-8 grid gap-3">
                <h2 className="font-semibold">
                    Recently posted manual journals
                </h2>
                <div className="overflow-x-auto rounded-md border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/60 text-left">
                            <tr>
                                <th className="p-3">Number</th>
                                <th className="p-3">Date</th>
                                <th className="p-3">Description</th>
                                <th className="p-3 text-right">
                                    Journal total
                                </th>
                                <th className="p-3 text-right">Lines</th>
                            </tr>
                        </thead>
                        <tbody>
                            {recent.length === 0 ? (
                                <tr>
                                    <td
                                        colSpan={5}
                                        className="p-4 text-muted-foreground"
                                    >
                                        No manual journals posted yet.
                                    </td>
                                </tr>
                            ) : (
                                recent.map((journal) => (
                                    <tr
                                        key={journal.number}
                                        className="border-t"
                                    >
                                        <td className="p-3 font-mono text-xs">
                                            {journal.number}
                                        </td>
                                        <td className="p-3">{journal.date}</td>
                                        <td className="p-3">
                                            {journal.description}
                                        </td>
                                        <td className="p-3 text-right">
                                            {Number(
                                                journal.total,
                                            ).toLocaleString(undefined, {
                                                minimumFractionDigits: 2,
                                                maximumFractionDigits: 2,
                                            })}
                                        </td>
                                        <td className="p-3 text-right">
                                            {journal.line_count}
                                        </td>
                                    </tr>
                                ))
                            )}
                        </tbody>
                    </table>
                </div>
            </section>
        </AppLayout>
    );
}
