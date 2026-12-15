import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
import { FieldError, PageHeader, PageNav } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import {
    index as groupsIndex,
    show as groupShow,
} from '@/routes/hr/payroll-groups';
import { create, index, store } from '@/routes/hr/payroll-runs';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from '../configuration-fields';

type Period = {
    id: number;
    cutoff_start: string;
    cutoff_end: string;
    pay_date: string;
    locked_at: string | null;
};

type Original = { id: number; payroll_period_id: number };

export default function CreatePayrollRun({
    groups,
    groupId,
    periods,
    originals,
    types,
}: {
    groups: { id: number; code: string; name: string }[];
    groupId: number | null;
    periods: Paginator<Period> | null;
    originals: Original[];
    types: Record<string, string>;
}) {
    const can = useCan();

    return (
        <AppLayout
            title="New payroll run"
            breadcrumbs={[
                { label: 'Human Resources' },
                {
                    label: 'Payroll runs',
                    href: can('hr.payroll.runs.view') ? index.url() : undefined,
                },
                { label: 'New run' },
            ]}
        >
            <PageHeader title="New payroll run" />
            <div className="grid max-w-3xl gap-6">
                <Card>
                    <CardHeader>
                        <CardTitle>Payroll group</CardTitle>
                    </CardHeader>
                    <CardContent>
                        {groups.length === 0 ? (
                            <div className="grid gap-3 text-sm text-muted-foreground">
                                <p>
                                    Create a payroll group and configure its
                                    calendar before starting a run.
                                </p>
                                {can('hr.payroll.settings.manage') && (
                                    <Button
                                        asChild
                                        variant="outline"
                                        className="w-fit"
                                    >
                                        <Link href={groupsIndex()}>
                                            Payroll groups
                                        </Link>
                                    </Button>
                                )}
                            </div>
                        ) : (
                            <Form
                                action={create()}
                                className="grid items-end gap-3 sm:grid-cols-[1fr_auto]"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <ConfigurationSelect
                                            name="group"
                                            label="Group"
                                            value={groupId?.toString()}
                                            options={Object.fromEntries(
                                                groups.map((group) => [
                                                    group.id,
                                                    group.code +
                                                        ' · ' +
                                                        group.name,
                                                ]),
                                            )}
                                            error={errors.group}
                                        />
                                        <Button
                                            disabled={processing}
                                            variant="outline"
                                        >
                                            Show periods
                                        </Button>
                                    </>
                                )}
                            </Form>
                        )}
                    </CardContent>
                </Card>
                {groupId !== null && periods !== null && (
                    <RunForm
                        key={groupId + ':' + periods.current_page}
                        groupId={groupId}
                        periods={periods}
                        originals={originals}
                        types={types}
                    />
                )}
            </div>
        </AppLayout>
    );
}

function RunForm({
    groupId,
    periods,
    originals,
    types,
}: {
    groupId: number;
    periods: Paginator<Period>;
    originals: Original[];
    types: Record<string, string>;
}) {
    const can = useCan();
    const [periodId, setPeriodId] = useState('');
    const [runType, setRunType] = useState('regular');
    const period = periods.data.find((row) => String(row.id) === periodId);
    const matchingRuns = originals.filter(
        (run) => run.payroll_period_id === period?.id,
    );
    const canCreate =
        period && (runType !== 'adjustment' || matchingRuns.length > 0);

    return (
        <Card>
            <CardHeader>
                <CardTitle>Draft inputs</CardTitle>
                <CardDescription>
                    Choose the calendar period. The draft uses that period’s
                    timekeeping cutoff.
                </CardDescription>
            </CardHeader>
            <CardContent className="grid gap-4">
                {periods.data.length === 0 ? (
                    <>
                        <p className="text-sm text-muted-foreground">
                            This group has no payroll periods.
                        </p>
                        {can('hr.payroll.settings.manage') && (
                            <Button asChild variant="outline" className="w-fit">
                                <Link href={groupShow(groupId)}>
                                    Configure the payroll calendar
                                </Link>
                            </Button>
                        )}
                    </>
                ) : (
                    <Form
                        action={store()}
                        className="grid gap-4"
                        transform={(data) => ({
                            ...data,
                            original_run_id:
                                data.original_run_id === 'unset'
                                    ? null
                                    : data.original_run_id,
                        })}
                    >
                        {({ errors, processing }) => (
                            <>
                                <input
                                    name="payroll_group_id"
                                    type="hidden"
                                    value={groupId}
                                />
                                <ConfigurationSelect
                                    name="payroll_period_id"
                                    label="Payroll period"
                                    onValueChange={setPeriodId}
                                    options={Object.fromEntries(
                                        periods.data.map((row) => [
                                            row.id,
                                            row.cutoff_start +
                                                ' to ' +
                                                row.cutoff_end,
                                        ]),
                                    )}
                                    error={errors.payroll_period_id}
                                />
                                {period && (
                                    <p className="text-sm text-muted-foreground">
                                        Calendar pay date {period.pay_date}.
                                        Cutoff{' '}
                                        {period.locked_at ? 'locked' : 'open'}.
                                    </p>
                                )}
                                <ConfigurationSelect
                                    name="run_type"
                                    label="Run type"
                                    value={runType}
                                    onValueChange={setRunType}
                                    options={types}
                                    error={errors.run_type}
                                />
                                {runType !== 'regular' && (
                                    <>
                                        <ConfigurationInput
                                            name="pay_date"
                                            label="Pay date"
                                            type="date"
                                            min={period?.cutoff_end}
                                            required
                                            error={errors.pay_date}
                                        />
                                        <ConfigurationInput
                                            name="reason"
                                            label="Reason"
                                            required
                                            maxLength={500}
                                            error={errors.reason}
                                        />
                                        {matchingRuns.length > 0 && (
                                            <ConfigurationSelect
                                                key={periodId + runType}
                                                name="original_run_id"
                                                label="Original regular run"
                                                options={Object.fromEntries(
                                                    matchingRuns.map((run) => [
                                                        run.id,
                                                        'Run #' + run.id,
                                                    ]),
                                                )}
                                                allowUnset={
                                                    runType === 'supplemental'
                                                }
                                                unsetLabel="No original run"
                                                error={errors.original_run_id}
                                            />
                                        )}
                                        {runType === 'adjustment' &&
                                            period &&
                                            matchingRuns.length === 0 && (
                                                <p className="text-sm text-muted-foreground">
                                                    Create a regular run for
                                                    this period before starting
                                                    an adjustment.
                                                </p>
                                            )}
                                    </>
                                )}
                                <FieldError
                                    message={
                                        errors.payroll_group_id ??
                                        errors.source_cutoff_revision ??
                                        errors.source_cutoff_period_id
                                    }
                                />
                                <Button
                                    disabled={!canCreate || processing}
                                    className="w-fit"
                                >
                                    Create draft
                                </Button>
                            </>
                        )}
                    </Form>
                )}
                <PageNav
                    data={periods}
                    noun="payroll periods"
                    href={(page) =>
                        create.url({ query: { group: groupId, page } })
                    }
                />
            </CardContent>
        </Card>
    );
}
