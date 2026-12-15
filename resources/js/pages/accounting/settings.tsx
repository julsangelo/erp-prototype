import { Link, router, useForm } from '@inertiajs/react';
import type { SubmitEvent } from 'react';
import { Card } from '@/components/inventory/settings-nav';
import {
    FieldError,
    fieldStyle,
    PageHeader,
    SelectBox,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Switch } from '@/components/ui/switch';
import AppLayout from '@/layouts/app-layout';
import {
    index as chartOfAccounts,
    loadDefault,
} from '@/routes/accounting/accounts';
import { update } from '@/routes/accounting/settings';

type Settings = {
    ledger_mode: string;
    fiscal_year_start_month: number;
    per_warehouse_accounts: boolean;
    books_closed_until: string | null;
};

export default function AccountingSettings({
    settings,
    ledgerModes,
    months,
    profile,
    chart,
}: {
    settings: Settings;
    ledgerModes: { value: string; label: string }[];
    months: { value: number; label: string }[];
    profile: { value: string; label: string };
    chart: {
        accounts: number;
        missing: number;
        seeded_profile: string | null;
        seeded_at: string | null;
    };
}) {
    const form = useForm({
        ledger_mode: settings.ledger_mode,
        fiscal_year_start_month: settings.fiscal_year_start_month,
        per_warehouse_accounts: settings.per_warehouse_accounts,
        books_closed_until: settings.books_closed_until ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    function submit(event?: SubmitEvent<HTMLFormElement>) {
        event?.preventDefault();
        form.submit(update(), { preserveScroll: true });
    }

    const load = () =>
        router.post(
            loadDefault(),
            { profile: profile.value },
            { preserveScroll: true },
        );

    return (
        <AppLayout
            title="Accounting settings"
            breadcrumbs={[
                { label: 'Settings' },
                { label: 'Accounting settings' },
            ]}
        >
            <div className="grid max-w-5xl gap-6">
                <PageHeader
                    title="Accounting settings"
                    subtitle="Ledger, fiscal year and the chart of accounts."
                    actions={
                        <Button
                            size="sm"
                            disabled={form.processing}
                            onClick={() => submit()}
                        >
                            {form.processing ? 'Saving…' : 'Save'}
                        </Button>
                    }
                />

                <form
                    onSubmit={submit}
                    noValidate
                    aria-label="Accounting settings"
                    className="grid gap-6"
                >
                    <Card title="General ledger" labelledBy="general-ledger">
                        <div className="grid grid-cols-[repeat(auto-fit,minmax(200px,1fr))] gap-4">
                            <div className="grid content-start gap-1.5">
                                <Label htmlFor="ledger-mode">Ledger</Label>
                                <SelectBox
                                    id="ledger-mode"
                                    value={form.data.ledger_mode}
                                    onChange={(value) =>
                                        form.setData('ledger_mode', value)
                                    }
                                    options={ledgerModes}
                                    invalid={Boolean(errors.ledger_mode)}
                                    className="h-10"
                                />
                                <FieldError message={errors.ledger_mode} />
                            </div>
                            <div className="grid content-start gap-1.5">
                                <Label htmlFor="fiscal-year">
                                    Fiscal year starts
                                </Label>
                                <SelectBox
                                    id="fiscal-year"
                                    value={String(
                                        form.data.fiscal_year_start_month,
                                    )}
                                    onChange={(value) =>
                                        form.setData(
                                            'fiscal_year_start_month',
                                            Number(value),
                                        )
                                    }
                                    options={months.map((month) => ({
                                        value: String(month.value),
                                        label: month.label,
                                    }))}
                                    invalid={Boolean(
                                        errors.fiscal_year_start_month,
                                    )}
                                    className="h-10"
                                />
                                <FieldError
                                    message={errors.fiscal_year_start_month}
                                />
                            </div>
                            <div className="grid content-start gap-1.5">
                                <Label htmlFor="books-closed">
                                    Books closed up to
                                </Label>
                                <Input
                                    id="books-closed"
                                    type="date"
                                    value={form.data.books_closed_until}
                                    onChange={(event) =>
                                        form.setData(
                                            'books_closed_until',
                                            event.target.value,
                                        )
                                    }
                                    aria-describedby="books-closed-help"
                                    className={fieldStyle}
                                />
                                <FieldError
                                    message={errors.books_closed_until}
                                />
                                <p
                                    id="books-closed-help"
                                    className="text-xs text-muted-foreground"
                                >
                                    Posting to the built-in ledger is blocked on
                                    or before this date. The close date can only
                                    move forward.
                                </p>
                            </div>
                            <div className="grid content-start gap-1.5">
                                <Label htmlFor="business-profile">
                                    Business profile
                                </Label>
                                <Input
                                    id="business-profile"
                                    value={
                                        profile.label +
                                        ' (from Purchasing settings)'
                                    }
                                    disabled
                                    className={fieldStyle}
                                />
                            </div>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            {form.data.ledger_mode === 'built_in'
                                ? 'Journal entries are posted to the GL from Reports › Journal entries; every account must be active in the chart.'
                                : 'Journal entries are exported as CSV for the accounting software; Post to GL is hidden.'}
                        </p>
                    </Card>

                    <Card
                        title="Features"
                        labelledBy="accounting-features"
                        description="A profile only pre-sets the switches."
                    >
                        <div className="flex items-center justify-between gap-4 rounded-md border border-border/70 px-3 py-2.5">
                            <div className="min-w-0">
                                <Label
                                    htmlFor="per-warehouse"
                                    className="font-medium"
                                >
                                    Accounts per warehouse
                                </Label>
                                <p
                                    id="per-warehouse-help"
                                    className="text-xs text-muted-foreground"
                                >
                                    One inventory account per branch, set in
                                    Account mapping. Off for Manufacturing;
                                    optional for Retail and Distribution.
                                </p>
                                <FieldError
                                    message={errors.per_warehouse_accounts}
                                />
                            </div>
                            <Switch
                                id="per-warehouse"
                                checked={form.data.per_warehouse_accounts}
                                onCheckedChange={(checked) =>
                                    form.setData(
                                        'per_warehouse_accounts',
                                        checked,
                                    )
                                }
                                aria-describedby="per-warehouse-help"
                            />
                        </div>
                    </Card>
                </form>

                <Card
                    title="Chart of accounts"
                    labelledBy="chart-seed"
                    actions={
                        <Link
                            href={chartOfAccounts().url}
                            className="text-sm underline underline-offset-4"
                        >
                            Open chart of accounts
                        </Link>
                    }
                >
                    <dl className="grid gap-1 text-sm sm:grid-cols-[12rem_1fr]">
                        <dt className="text-muted-foreground">Accounts</dt>
                        <dd>{chart.accounts}</dd>
                        <dt className="text-muted-foreground">Seeded from</dt>
                        <dd>
                            {chart.seeded_profile
                                ? chart.seeded_profile +
                                  (chart.seeded_at
                                      ? ' profile on ' + chart.seeded_at
                                      : ' profile')
                                : 'Not seeded yet'}
                        </dd>
                        <dt className="text-muted-foreground">
                            Missing for {profile.label}
                        </dt>
                        <dd>
                            {chart.missing === 0
                                ? 'None'
                                : chart.missing +
                                  (chart.missing === 1
                                      ? ' account'
                                      : ' accounts')}
                        </dd>
                    </dl>
                    <p className="text-sm text-muted-foreground">
                        Loading a profile only adds accounts that are missing.
                        It never deletes or renames an account.
                    </p>
                    {chart.missing > 0 && (
                        <div>
                            <Button size="sm" variant="outline" onClick={load}>
                                {chart.accounts === 0
                                    ? 'Load default chart for ' + profile.label
                                    : 'Add missing accounts for ' +
                                      profile.label}
                            </Button>
                        </div>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}
