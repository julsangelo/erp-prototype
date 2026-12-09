import { Link, router, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import {
    ConfirmButton,
    FieldError,
    numCell,
    PageHeader,
} from '@/components/inventory/shared';
import StatusBadge from '@/components/status-badge';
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
import { cn } from '@/lib/utils';
import {
    destroy,
    index,
    post,
    store,
    update,
} from '@/routes/accounting/opening-balances';

type GridRow = {
    id: number;
    code: string;
    name: string;
    type: string;
    normal: 'Dr' | 'Cr';
    control: string | null;
};

type Journal = {
    id: number;
    number: string;
    status: 'draft' | 'posted' | 'reversed';
    status_label: string;
    as_of: string;
    go_live: string;
    memo: string | null;
    prepared_by: string | null;
    posted_by: string | null;
    posted_at: string | null;
    is_preparer: boolean;
    debit: string;
    credit: string;
    difference: { amount: string; side: 'Dr' | 'Cr' | '' };
};

type Values = Record<string, { debit: string; credit: string }>;

const AMOUNT = /^\d{0,14}(\.\d{0,4})?$/;

function cents(value: string): number {
    const parsed = Number(value.replace(/,/g, ''));

    return Number.isFinite(parsed) ? Math.round(parsed * 100) : 0;
}

function format(value: number): string {
    return (Math.abs(value) / 100).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
}

function dayBefore(date: string): string {
    const day = new Date(date + 'T00:00:00Z');

    if (Number.isNaN(day.getTime())) {
        return '';
    }

    day.setUTCDate(day.getUTCDate() - 1);

    return day.toISOString().slice(0, 10);
}

export default function OpeningBalances({
    journal,
    journals,
    values: initial,
    grid,
    equity,
    defaultGoLive,
    can,
}: {
    journal: Journal | null;
    journals: {
        id: number;
        number: string;
        status_label: string;
        as_of: string;
    }[];
    values: Values;
    grid: GridRow[];
    equity: { code: string; name: string };
    defaultGoLive: string;
    can: { prepare: boolean; post: boolean };
}) {
    const { props } = usePage();
    const errors = (props.errors ?? {}) as Record<string, string>;
    const editable =
        can.prepare && (journal === null || journal.status === 'draft');
    const [values, setValues] = useState<Values>(initial);
    const [goLive, setGoLive] = useState(journal?.go_live ?? defaultGoLive);
    const [memo, setMemo] = useState(journal?.memo ?? '');
    const [search, setSearch] = useState('');
    const [processing, setProcessing] = useState(false);

    const totals = useMemo(() => {
        let debit = 0;
        let credit = 0;

        for (const row of grid) {
            debit += cents(values[row.id]?.debit ?? '');
            credit += cents(values[row.id]?.credit ?? '');
        }

        return { debit, credit, difference: debit - credit };
    }, [grid, values]);

    const visible = grid.filter((row) => {
        const term = search.trim().toLowerCase();

        if (!editable && !values[row.id]) {
            return false;
        }

        return (
            term === '' ||
            row.code.includes(term) ||
            row.name.toLowerCase().includes(term)
        );
    });

    const set = (id: number, side: 'debit' | 'credit', value: string) => {
        if (!AMOUNT.test(value)) {
            return;
        }

        setValues((current) => ({
            ...current,
            [id]: {
                debit: side === 'debit' ? value : '',
                credit: side === 'credit' ? value : '',
            },
        }));
    };

    const save = () => {
        const lines = Object.entries(values)
            .filter(
                ([, value]) =>
                    cents(value.debit) > 0 || cents(value.credit) > 0,
            )
            .map(([id, value]) => ({
                gl_account_id: Number(id),
                debit: value.debit,
                credit: value.credit,
            }));
        const data = { go_live: goLive, memo, lines };
        const options = {
            preserveScroll: true,
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
        };

        if (journal && journal.status === 'draft') {
            router.put(update(journal.id).url, data, options);
        } else {
            router.post(store().url, data, options);
        }
    };

    const differenceSide =
        totals.difference > 0 ? 'Cr' : totals.difference < 0 ? 'Dr' : '';
    const lineErrors = Object.entries(errors).filter(([key]) =>
        key.startsWith('lines'),
    );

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
                subtitle={
                    'Balances of the non-control accounts as of the day before go-live. The difference goes to ' +
                    equity.code +
                    ' ' +
                    equity.name +
                    '. Control accounts get their balance from their own module.'
                }
                actions={
                    <>
                        {editable && journal?.status === 'draft' && (
                            <ConfirmButton
                                variant="outline"
                                label="Discard draft"
                                title={'Discard ' + journal.number + '?'}
                                description="The draft and its balances are deleted. Nothing was posted."
                                onConfirm={() =>
                                    router.delete(destroy(journal.id).url)
                                }
                            />
                        )}
                        {editable && (
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={processing}
                                onClick={save}
                            >
                                {processing ? 'Saving…' : 'Save draft'}
                            </Button>
                        )}
                        {can.post && journal?.status === 'draft' && (
                            <ConfirmButton
                                label={'Post ' + journal.number}
                                disabled={journal.is_preparer}
                                title={'Post ' + journal.number + '?'}
                                description={
                                    'The balances are posted as of ' +
                                    journal.as_of +
                                    ', the difference to ' +
                                    equity.code +
                                    '. A posted journal cannot be changed.'
                                }
                                onConfirm={() =>
                                    router.post(
                                        post(journal.id).url,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            />
                        )}
                    </>
                }
            />
            {journal?.status === 'draft' && journal.is_preparer && can.post && (
                <p className="text-sm text-muted-foreground">
                    You prepared this journal, so another user with posting
                    rights must post it.
                </p>
            )}
            {(errors.journal ||
                errors.journals ||
                errors.lines ||
                errors.go_live) && (
                <p role="alert" className="text-sm text-destructive">
                    {errors.journal ??
                        errors.journals ??
                        errors.lines ??
                        errors.go_live}
                </p>
            )}
            {lineErrors
                .filter(([key]) => key !== 'lines')
                .map(([key, message]) => (
                    <p
                        key={key}
                        role="alert"
                        className="text-sm text-destructive"
                    >
                        {message}
                    </p>
                ))}

            <section className="grid gap-4 rounded-md border border-border p-4 sm:grid-cols-[repeat(auto-fit,minmax(200px,1fr))]">
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="go-live">Go-live date</Label>
                    <Input
                        id="go-live"
                        type="date"
                        value={goLive}
                        disabled={!editable}
                        onChange={(event) => setGoLive(event.target.value)}
                        aria-describedby="as-of-help"
                    />
                    <p
                        id="as-of-help"
                        className="text-xs text-muted-foreground"
                    >
                        As of {dayBefore(goLive) || '—'} (the day before
                        go-live)
                    </p>
                    <FieldError message={errors.go_live} />
                </div>
                <div className="grid content-start gap-1.5">
                    <Label htmlFor="memo">Memo</Label>
                    <Input
                        id="memo"
                        value={memo}
                        maxLength={250}
                        disabled={!editable}
                        onChange={(event) => setMemo(event.target.value)}
                    />
                </div>
                <dl className="grid content-start gap-1 text-sm">
                    <dt className="text-xs text-muted-foreground">Journal</dt>
                    <dd className="flex flex-wrap items-center gap-2">
                        {journal ? (
                            <>
                                <span className="font-mono text-xs">
                                    {journal.number}
                                </span>
                                <StatusBadge
                                    tone={
                                        journal.status === 'draft'
                                            ? 'warning'
                                            : 'success'
                                    }
                                >
                                    {journal.status_label}
                                </StatusBadge>
                            </>
                        ) : (
                            'Not saved yet (numbered OBJ- on save)'
                        )}
                    </dd>
                    {journal?.prepared_by && (
                        <dd className="text-xs text-muted-foreground">
                            Prepared by {journal.prepared_by}
                            {journal.posted_by &&
                                ' · posted ' +
                                    (journal.posted_at ?? '') +
                                    ' by ' +
                                    journal.posted_by}
                        </dd>
                    )}
                </dl>
            </section>

            {journals.length > 1 && (
                <nav
                    aria-label="Opening balance journals"
                    className="flex flex-wrap gap-2 text-sm"
                >
                    {journals.map((item) => (
                        <Link
                            key={item.id}
                            href={index({ query: { journal: item.id } }).url}
                            className={cn(
                                'rounded-md border border-border px-2 py-1',
                                item.id === journal?.id &&
                                    'bg-muted font-medium',
                            )}
                        >
                            {item.number} · {item.status_label} · {item.as_of}
                        </Link>
                    ))}
                </nav>
            )}

            {editable && (
                <label className="grid w-fit gap-1.5 text-xs text-muted-foreground">
                    Find an account
                    <Input
                        className="h-9 w-64"
                        value={search}
                        placeholder="Code or account name"
                        onChange={(event) => setSearch(event.target.value)}
                    />
                </label>
            )}

            <div className="min-w-0 rounded-md border border-border">
                <Table>
                    <caption className="sr-only">
                        Opening balance per account
                    </caption>
                    <TableHeader className="bg-muted/60">
                        <TableRow>
                            <TableHead scope="col">Code</TableHead>
                            <TableHead scope="col">Account</TableHead>
                            <TableHead scope="col">Normal</TableHead>
                            <TableHead scope="col" className={numCell}>
                                Debit (₱)
                            </TableHead>
                            <TableHead scope="col" className={numCell}>
                                Credit (₱)
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {visible.map((row) => (
                            <TableRow
                                key={row.id}
                                className={cn(
                                    row.control && 'text-muted-foreground',
                                )}
                            >
                                <TableCell className="font-mono text-xs">
                                    {row.code}
                                </TableCell>
                                <TableCell>
                                    {row.name}
                                    {row.control && (
                                        <span className="block text-xs">
                                            Control account · from {row.control}
                                        </span>
                                    )}
                                </TableCell>
                                <TableCell>{row.normal}</TableCell>
                                {(['debit', 'credit'] as const).map((side) => (
                                    <TableCell key={side} className={numCell}>
                                        {row.control ? (
                                            '—'
                                        ) : editable ? (
                                            <Input
                                                inputMode="decimal"
                                                aria-label={
                                                    side +
                                                    ' balance of ' +
                                                    row.code +
                                                    ' ' +
                                                    row.name
                                                }
                                                className="ml-auto h-8 w-36 text-right tabular-nums"
                                                value={
                                                    values[row.id]?.[side] ?? ''
                                                }
                                                onChange={(event) =>
                                                    set(
                                                        row.id,
                                                        side,
                                                        event.target.value,
                                                    )
                                                }
                                            />
                                        ) : (
                                            values[row.id]?.[side] || ''
                                        )}
                                    </TableCell>
                                ))}
                            </TableRow>
                        ))}
                        {visible.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={5}
                                    className="py-6 text-center text-muted-foreground"
                                >
                                    No accounts to show.
                                </TableCell>
                            </TableRow>
                        )}
                        <TableRow className="border-t-2 font-medium">
                            <TableCell colSpan={3}>Total</TableCell>
                            <TableCell className={numCell}>
                                {format(totals.debit)}
                            </TableCell>
                            <TableCell className={numCell}>
                                {format(totals.credit)}
                            </TableCell>
                        </TableRow>
                        <TableRow className="font-medium">
                            <TableCell className="font-mono text-xs">
                                {equity.code}
                            </TableCell>
                            <TableCell colSpan={2}>
                                {equity.name} (difference)
                            </TableCell>
                            <TableCell className={numCell}>
                                {differenceSide === 'Dr'
                                    ? format(totals.difference)
                                    : ''}
                            </TableCell>
                            <TableCell className={numCell}>
                                {differenceSide === 'Cr'
                                    ? format(totals.difference)
                                    : ''}
                            </TableCell>
                        </TableRow>
                    </TableBody>
                </Table>
            </div>
        </AppLayout>
    );
}
