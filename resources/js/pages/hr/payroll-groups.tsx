import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
import { PageNav } from '@/components/inventory/shared';
import {
    AlertDialog,
    AlertDialogCancel,
    AlertDialogContent,
    AlertDialogDescription,
    AlertDialogFooter,
    AlertDialogHeader,
    AlertDialogTitle,
    AlertDialogTrigger,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index, show, store, update } from '@/routes/hr/payroll-groups';
import {
    lock as lockPeriod,
    store as storePeriod,
    update as updatePeriod,
} from '@/routes/hr/payroll-groups/periods';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type GroupSummary = {
    id: number;
    code: string;
    name: string;
    pay_basis: string;
    frequency: string;
    policy_complete: boolean;
};

type PayrollGroup = Omit<GroupSummary, 'policy_complete'> & {
    currency: 'PHP';
    timezone: string;
    proration_method: string | null;
    scheduled_days: string | null;
    scheduled_hours: string | null;
    holiday_treatment: string | null;
    rounding_mode: string | null;
    rounding_scale: number | null;
};

const periodFields = [
    ['cutoff_start', 'Cutoff start'],
    ['cutoff_end', 'Cutoff end'],
    ['pay_date', 'Pay date'],
] as const;

type Period = { id: number; locked_at: string | null } & Record<
    (typeof periodFields)[number][0],
    string
>;

type PayrollOptions = Record<
    | 'pay_basis'
    | 'frequency'
    | 'proration_method'
    | 'holiday_treatment'
    | 'rounding_mode',
    Record<string, string>
> & { max_rounding_scale: number };

type Props = {
    groups: Paginator<GroupSummary>;
    group: PayrollGroup | null;
    policyComplete: boolean;
    periods: Paginator<Period> | null;
    options: PayrollOptions;
};

export default function PayrollGroups({
    groups,
    group,
    policyComplete,
    periods,
    options,
}: Props) {
    const canManage = useCan()('hr.payroll.settings.manage');

    return (
        <AppLayout
            title="Payroll groups"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Payroll groups', href: index.url() },
            ]}
        >
            <h1 className="text-2xl font-semibold tracking-tight">
                Payroll groups
            </h1>
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(22rem,2fr)]">
                <div className="grid min-w-0 gap-6">
                    <Card>
                        <CardContent className="grid gap-4">
                            {canManage && group && (
                                <Button
                                    asChild
                                    variant="outline"
                                    className="w-fit"
                                >
                                    <Link
                                        href={index({
                                            query: {
                                                page: groups.current_page,
                                            },
                                        })}
                                    >
                                        Add payroll group
                                    </Link>
                                </Button>
                            )}
                            <Table>
                                <TableHeader>
                                    <TableRow>
                                        <TableHead scope="col">Group</TableHead>
                                        <TableHead scope="col">Basis</TableHead>
                                        <TableHead scope="col">
                                            Frequency
                                        </TableHead>
                                        <TableHead scope="col">
                                            Policy
                                        </TableHead>
                                    </TableRow>
                                </TableHeader>
                                <TableBody>
                                    {groups.data.map((row) => (
                                        <TableRow
                                            key={row.id}
                                            data-state={
                                                row.id === group?.id
                                                    ? 'selected'
                                                    : undefined
                                            }
                                        >
                                            <TableCell>
                                                <Link
                                                    href={show(row.id, {
                                                        query: {
                                                            page: groups.current_page,
                                                        },
                                                    })}
                                                    className="font-medium underline underline-offset-4"
                                                    aria-current={
                                                        row.id === group?.id
                                                            ? 'page'
                                                            : undefined
                                                    }
                                                >
                                                    {row.name}
                                                </Link>
                                                <p className="text-xs text-muted-foreground">
                                                    {row.code}
                                                </p>
                                            </TableCell>
                                            <TableCell>
                                                {
                                                    options.pay_basis[
                                                        row.pay_basis
                                                    ]
                                                }
                                            </TableCell>
                                            <TableCell>
                                                {
                                                    options.frequency[
                                                        row.frequency
                                                    ]
                                                }
                                            </TableCell>
                                            <TableCell>
                                                <PolicyStatus
                                                    complete={
                                                        row.policy_complete
                                                    }
                                                />
                                            </TableCell>
                                        </TableRow>
                                    ))}
                                    {groups.data.length === 0 && (
                                        <TableRow>
                                            <TableCell
                                                colSpan={4}
                                                className="py-8 text-center text-muted-foreground"
                                            >
                                                No payroll groups yet.
                                            </TableCell>
                                        </TableRow>
                                    )}
                                </TableBody>
                            </Table>
                            <PageNav
                                data={groups}
                                noun="payroll groups"
                                href={(page) =>
                                    group
                                        ? show.url(group.id, {
                                              query: {
                                                  page,
                                                  period_page:
                                                      periods?.current_page,
                                              },
                                          })
                                        : index.url({ query: { page } })
                                }
                            />
                        </CardContent>
                    </Card>
                    {canManage && group && periods && (
                        <PayrollPeriods
                            key={group.id}
                            groupId={group.id}
                            groupPage={groups.current_page}
                            periods={periods}
                        />
                    )}
                </div>
                {canManage && (
                    <GroupForm
                        key={group?.id ?? 'new'}
                        group={group}
                        complete={policyComplete}
                        options={options}
                    />
                )}
            </div>
        </AppLayout>
    );
}

function PolicyStatus({ complete }: { complete: boolean }) {
    return (
        <Badge variant={complete ? 'secondary' : 'outline'}>
            {complete ? 'Complete' : 'Incomplete'}
        </Badge>
    );
}

function GroupForm({
    group,
    complete,
    options,
}: {
    group: PayrollGroup | null;
    complete: boolean;
    options: PayrollOptions;
}) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    {group ? 'Edit payroll group' : 'New payroll group'}
                </CardTitle>
                {group && (
                    <CardDescription>
                        {group.code} · {group.currency}
                    </CardDescription>
                )}
            </CardHeader>
            <CardContent>
                <Form
                    action={group ? update(group.id) : store()}
                    transform={(data) => ({
                        ...data,
                        proration_method:
                            data.proration_method === 'unset'
                                ? null
                                : data.proration_method,
                        holiday_treatment:
                            data.holiday_treatment === 'unset'
                                ? null
                                : data.holiday_treatment,
                        rounding_mode:
                            data.rounding_mode === 'unset'
                                ? null
                                : data.rounding_mode,
                    })}
                    options={{ preserveScroll: true }}
                    className="grid gap-4"
                >
                    {({ errors, processing }) => (
                        <>
                            <input type="hidden" name="currency" value="PHP" />
                            {!group && (
                                <ConfigurationInput
                                    name="code"
                                    label="Code"
                                    maxLength={20}
                                    required
                                    error={errors.code}
                                />
                            )}
                            <ConfigurationInput
                                name="name"
                                label="Name"
                                defaultValue={group?.name}
                                maxLength={255}
                                required
                                error={errors.name}
                            />
                            <ConfigurationInput
                                name="timezone"
                                label="Time zone"
                                defaultValue={group?.timezone}
                                placeholder="Asia/Manila"
                                required
                                error={errors.timezone}
                            />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <ConfigurationSelect
                                    name="pay_basis"
                                    label="Pay basis"
                                    value={group?.pay_basis}
                                    options={options.pay_basis}
                                    error={errors.pay_basis}
                                />
                                <ConfigurationSelect
                                    name="frequency"
                                    label="Pay frequency"
                                    value={group?.frequency}
                                    options={options.frequency}
                                    error={errors.frequency}
                                />
                            </div>
                            <div className="grid gap-4 border-t pt-4">
                                <div className="flex flex-wrap items-center gap-2">
                                    <h2 className="font-medium">
                                        Payroll policy
                                    </h2>
                                    <PolicyStatus complete={complete} />
                                </div>
                                {!complete && (
                                    <p className="text-sm text-muted-foreground">
                                        Complete every policy field to enable
                                        calculations for this group.
                                    </p>
                                )}
                                <ConfigurationSelect
                                    name="proration_method"
                                    label="Proration method"
                                    value={group?.proration_method}
                                    options={options.proration_method}
                                    error={errors.proration_method}
                                    allowUnset
                                />
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <ConfigurationInput
                                        name="scheduled_days"
                                        label="Scheduled days per cutoff"
                                        inputMode="decimal"
                                        maxLength={9}
                                        defaultValue={
                                            group?.scheduled_days ?? ''
                                        }
                                        error={errors.scheduled_days}
                                    />
                                    <ConfigurationInput
                                        name="scheduled_hours"
                                        label="Scheduled hours per cutoff"
                                        inputMode="decimal"
                                        maxLength={9}
                                        defaultValue={
                                            group?.scheduled_hours ?? ''
                                        }
                                        error={errors.scheduled_hours}
                                    />
                                </div>
                                <ConfigurationSelect
                                    name="holiday_treatment"
                                    label="Holiday treatment"
                                    value={group?.holiday_treatment}
                                    options={options.holiday_treatment}
                                    error={errors.holiday_treatment}
                                    allowUnset
                                />
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <ConfigurationSelect
                                        name="rounding_mode"
                                        label="Rounding mode"
                                        value={group?.rounding_mode}
                                        options={options.rounding_mode}
                                        error={errors.rounding_mode}
                                        allowUnset
                                    />
                                    <ConfigurationInput
                                        name="rounding_scale"
                                        label="Rounding decimal places"
                                        type="number"
                                        min={0}
                                        max={options.max_rounding_scale}
                                        step={1}
                                        defaultValue={
                                            group?.rounding_scale ?? ''
                                        }
                                        error={errors.rounding_scale}
                                    />
                                </div>
                            </div>
                            <Button
                                type="submit"
                                disabled={processing}
                                className="w-fit"
                            >
                                Save payroll group
                            </Button>
                        </>
                    )}
                </Form>
            </CardContent>
        </Card>
    );
}

function PayrollPeriods({
    groupId,
    groupPage,
    periods,
}: {
    groupId: number;
    groupPage: number;
    periods: Paginator<Period>;
}) {
    const [selection, setSelection] = useState<number | 'new' | null>(null);
    const period = periods.data.find(({ id }) => id === selection);

    return (
        <Card>
            <CardHeader className="flex flex-wrap items-center justify-between gap-3">
                <CardTitle>Regular payroll periods</CardTitle>
                <Button
                    variant="outline"
                    size="sm"
                    onClick={() => setSelection('new')}
                >
                    Add period
                </Button>
            </CardHeader>
            <CardContent className="grid gap-4">
                <Table>
                    <TableHeader>
                        <TableRow>
                            {periodFields.map(([name, label]) => (
                                <TableHead key={name} scope="col">
                                    {label}
                                </TableHead>
                            ))}
                            <TableHead scope="col">
                                <span className="sr-only">Actions</span>
                            </TableHead>
                        </TableRow>
                    </TableHeader>
                    <TableBody>
                        {periods.data.map((row) => (
                            <TableRow
                                key={row.id}
                                data-state={
                                    row.id === selection
                                        ? 'selected'
                                        : undefined
                                }
                            >
                                {periodFields.map(([name]) => (
                                    <TableCell key={name}>
                                        {row[name]}
                                    </TableCell>
                                ))}
                                <TableCell>
                                    <div className="flex items-center justify-end gap-2">
                                        {row.locked_at ? (
                                            <Badge variant="outline">
                                                Locked
                                            </Badge>
                                        ) : (
                                            <>
                                                <Button
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        setSelection(row.id)
                                                    }
                                                    aria-label={
                                                        'Edit cutoff starting ' +
                                                        row.cutoff_start
                                                    }
                                                >
                                                    Edit
                                                </Button>
                                                <LockPeriod
                                                    groupId={groupId}
                                                    period={row}
                                                    onLocked={() =>
                                                        setSelection(null)
                                                    }
                                                />
                                            </>
                                        )}
                                    </div>
                                </TableCell>
                            </TableRow>
                        ))}
                        {periods.data.length === 0 && (
                            <TableRow>
                                <TableCell
                                    colSpan={4}
                                    className="py-8 text-center text-muted-foreground"
                                >
                                    No periods scheduled for this group.
                                </TableCell>
                            </TableRow>
                        )}
                    </TableBody>
                </Table>
                <PageNav
                    data={periods}
                    noun="periods"
                    href={(period_page) =>
                        show.url(groupId, {
                            query: { page: groupPage, period_page },
                        })
                    }
                />
                {(selection === 'new' || (period && !period.locked_at)) && (
                    <Form
                        key={selection}
                        action={
                            period
                                ? updatePeriod({
                                      payrollGroup: groupId,
                                      period: period.id,
                                  })
                                : storePeriod(groupId)
                        }
                        onSuccess={() => setSelection(null)}
                        options={{ preserveScroll: true }}
                        className="grid gap-4 border-t pt-4"
                    >
                        {({ errors, processing }) => (
                            <>
                                <h2 className="font-medium">
                                    {period ? 'Edit period' : 'New period'}
                                </h2>
                                <div className="grid gap-4 sm:grid-cols-3">
                                    {periodFields.map(([name, label]) => (
                                        <ConfigurationInput
                                            key={name}
                                            name={name}
                                            label={label}
                                            type="date"
                                            defaultValue={period?.[name]}
                                            required
                                            error={errors[name]}
                                        />
                                    ))}
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button type="submit" disabled={processing}>
                                        Save period
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={() => setSelection(null)}
                                    >
                                        Cancel
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                )}
            </CardContent>
        </Card>
    );
}

function LockPeriod({
    groupId,
    period,
    onLocked,
}: {
    groupId: number;
    period: Period;
    onLocked: () => void;
}) {
    const [open, setOpen] = useState(false);

    return (
        <AlertDialog open={open} onOpenChange={setOpen}>
            <AlertDialogTrigger asChild>
                <Button type="button" variant="outline" size="sm">
                    Lock cutoff
                </Button>
            </AlertDialogTrigger>
            <AlertDialogContent>
                <AlertDialogHeader>
                    <AlertDialogTitle>Lock payroll cutoff?</AlertDialogTitle>
                    <AlertDialogDescription>
                        This locks {period.cutoff_start} through{' '}
                        {period.cutoff_end}. Corrections for these dates must be
                        recorded as later adjustments.
                    </AlertDialogDescription>
                </AlertDialogHeader>
                <Form
                    action={lockPeriod({
                        payrollGroup: groupId,
                        period: period.id,
                    })}
                    onSuccess={() => {
                        setOpen(false);
                        onLocked();
                    }}
                >
                    {({ processing }) => (
                        <AlertDialogFooter>
                            <AlertDialogCancel>Cancel</AlertDialogCancel>
                            <Button type="submit" disabled={processing}>
                                Lock cutoff
                            </Button>
                        </AlertDialogFooter>
                    )}
                </Form>
            </AlertDialogContent>
        </AlertDialog>
    );
}
