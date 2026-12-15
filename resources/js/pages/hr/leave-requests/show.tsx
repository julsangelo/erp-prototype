import { Form, Link } from '@inertiajs/react';
import { FieldError, PageHeader } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { create as changeAssignment } from '@/routes/hr/employees/assignments';
import { show as employeeSchedule } from '@/routes/hr/employees/schedule';
import {
    approve,
    cancel,
    index,
    reject,
    reverse,
    submit,
} from '@/routes/hr/leave-requests';
import { ConfigurationInput } from '../configuration-fields';
import LeaveForm, { halfDayPortions, statuses } from './leave-form';
import type { HalfDay, LeaveDetail, Option } from './leave-form';

const events = {
    created: 'Draft created',
    revised: 'New revision saved',
    submitted: 'Submitted',
    withdrawn_for_revision: 'Withdrawn for revision',
    approved: 'Approved',
    rejected: 'Rejected',
    cancelled: 'Cancelled',
    reversed: 'Approval reversed',
};

type HistoryEntry = {
    event: keyof typeof events;
    revision: number;
    actor: string | null;
    at: string;
    reason?: string;
    assignee?: string | null;
    starts_on?: string;
    ends_on?: string;
    leave_type?: string | null;
    half_days?: HalfDay[];
    duration_units?: number;
};

export default function ShowLeaveRequest({
    leave,
    history,
    assignment,
    reviewStep,
    editable,
    cancellable,
    reversible,
    types,
}: {
    leave: LeaveDetail;
    history: HistoryEntry[];
    assignment: { name: string | null; resolved: boolean } | null;
    reviewStep: number | null;
    editable: boolean;
    cancellable: boolean;
    reversible: boolean;
    types: Option[];
}) {
    const can = useCan();
    const title = `Leave request #${leave.id}`;

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Leave requests', href: index.url() },
                { label: title },
            ]}
        >
            <PageHeader
                title={title}
                actions={
                    <Badge variant="outline">{statuses[leave.status]}</Badge>
                }
            />
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)]">
                <div className="grid gap-6">
                    <Card>
                        <CardHeader>
                            <CardTitle>{leave.employee_name}</CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            <dl className="grid gap-4 text-sm sm:grid-cols-2">
                                <div>
                                    <dt className="text-muted-foreground">
                                        Leave type
                                    </dt>
                                    <dd>{leave.leave_type}</dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Dates
                                    </dt>
                                    <dd>
                                        {leave.starts_on} – {leave.ends_on}
                                    </dd>
                                </div>
                                <div>
                                    <dt className="text-muted-foreground">
                                        Revision
                                    </dt>
                                    <dd>{leave.revision}</dd>
                                </div>
                                {leave.duration_units !== null && (
                                    <div>
                                        <dt className="text-muted-foreground">
                                            Scheduled leave days
                                        </dt>
                                        <dd>{leave.duration_units / 2}</dd>
                                    </div>
                                )}
                            </dl>
                            {leave.half_days.length > 0 && (
                                <ul
                                    className="grid gap-1 text-sm"
                                    aria-label="Half-days"
                                >
                                    {leave.half_days.map(
                                        ({ date, portion }) => (
                                            <li key={date}>
                                                {date} ·{' '}
                                                {halfDayPortions[portion]}
                                            </li>
                                        ),
                                    )}
                                </ul>
                            )}
                            {assignment && (
                                <p className="text-sm">
                                    {assignment.resolved
                                        ? `Assigned to ${assignment.name}`
                                        : 'Approval setup is unresolved. The requester can withdraw and resubmit after the reporting line is resolved.'}
                                </p>
                            )}
                            {cancellable &&
                                (can('hr.leave.request') ||
                                    can('hr.leave.manage')) && (
                                    <LeaveAction
                                        action={cancel(leave.id)}
                                        label="Cancel request"
                                        revision={leave.revision}
                                    />
                                )}
                        </CardContent>
                    </Card>
                    {editable && can('hr.leave.request') && (
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {leave.status === 'submitted'
                                        ? 'Revise request'
                                        : 'Edit draft'}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <LeaveForm
                                    key={leave.revision}
                                    leave={leave}
                                    types={types}
                                />
                                {leave.status === 'draft' && (
                                    <Form
                                        action={submit(leave.id)}
                                        errorBag="leaveSubmit"
                                        className="grid gap-2 border-t pt-4"
                                    >
                                        {({ errors, processing }) => (
                                            <>
                                                <input
                                                    type="hidden"
                                                    name="revision"
                                                    value={leave.revision}
                                                />
                                                <ActionErrors errors={errors} />
                                                {errors.approval &&
                                                    can(
                                                        'hr.employees.manage',
                                                    ) && (
                                                        <Link
                                                            className="text-sm underline"
                                                            href={changeAssignment(
                                                                leave.employee_id,
                                                            )}
                                                        >
                                                            Update employment
                                                            assignment
                                                        </Link>
                                                    )}
                                                {errors.schedule &&
                                                    can(
                                                        'hr.schedules.view',
                                                    ) && (
                                                        <Link
                                                            className="text-sm underline"
                                                            href={employeeSchedule(
                                                                leave.employee_id,
                                                            )}
                                                        >
                                                            Review employee
                                                            schedule
                                                        </Link>
                                                    )}
                                                <Button
                                                    type="submit"
                                                    disabled={processing}
                                                    className="justify-self-start"
                                                >
                                                    Submit for approval
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                )}
                            </CardContent>
                        </Card>
                    )}
                    {reviewStep !== null && can('hr.leave.approve') && (
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    Review revision {leave.revision}
                                </CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <LeaveAction
                                    action={approve(leave.id)}
                                    label="Approve"
                                    revision={leave.revision}
                                    step={reviewStep}
                                />
                                <LeaveAction
                                    action={reject(leave.id)}
                                    label="Reject"
                                    revision={leave.revision}
                                    step={reviewStep}
                                    reason="Rejection reason"
                                />
                            </CardContent>
                        </Card>
                    )}
                    {reversible && can('hr.leave.manage') && (
                        <Card>
                            <CardHeader>
                                <CardTitle>Reverse approval</CardTitle>
                            </CardHeader>
                            <CardContent>
                                <LeaveAction
                                    action={reverse(leave.id)}
                                    label="Reverse approval"
                                    revision={leave.revision}
                                    reason="Reversal reason"
                                />
                            </CardContent>
                        </Card>
                    )}
                </div>
                <Card>
                    <CardHeader>
                        <CardTitle>History</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <ol className="grid gap-4 text-sm">
                            {[...history].reverse().map((entry, index) => (
                                <li
                                    key={history.length - index}
                                    className="grid gap-1 border-b pb-4 last:border-0 last:pb-0"
                                >
                                    <p className="font-medium">
                                        {events[entry.event]} · Revision{' '}
                                        {entry.revision}
                                    </p>
                                    <p className="text-muted-foreground">
                                        {entry.actor ?? 'Former user'} ·{' '}
                                        <time dateTime={entry.at}>
                                            {new Date(
                                                entry.at,
                                            ).toLocaleString()}
                                        </time>
                                    </p>
                                    {entry.starts_on && (
                                        <p>
                                            {entry.leave_type} ·{' '}
                                            {entry.starts_on} – {entry.ends_on}{' '}
                                            · {(entry.duration_units ?? 0) / 2}{' '}
                                            days
                                        </p>
                                    )}
                                    {entry.half_days?.map(
                                        ({ date, portion }) => (
                                            <p key={date}>
                                                {date} ·{' '}
                                                {halfDayPortions[portion]}
                                            </p>
                                        ),
                                    )}
                                    {entry.assignee && (
                                        <p>Assigned to {entry.assignee}</p>
                                    )}
                                    {entry.reason && (
                                        <p className="break-words whitespace-pre-wrap">
                                            {entry.reason}
                                        </p>
                                    )}
                                </li>
                            ))}
                        </ol>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}

function ActionErrors({ errors }: { errors: Record<string, string> }) {
    return Object.entries(errors)
        .filter(([field]) => field !== 'reason')
        .map(([field, message]) => (
            <FieldError key={field} message={message} />
        ));
}

function LeaveAction({
    action,
    label,
    revision,
    step,
    reason,
}: {
    action: ReturnType<typeof approve>;
    label: string;
    revision: number;
    step?: number;
    reason?: string;
}) {
    return (
        <Form action={action} errorBag={label} className="grid gap-2">
            {({ errors, processing }) => (
                <>
                    <input type="hidden" name="revision" value={revision} />
                    {step !== undefined && (
                        <input type="hidden" name="step" value={step} />
                    )}
                    {reason && (
                        <ConfigurationInput
                            name="reason"
                            label={reason}
                            required
                            maxLength={1000}
                            error={errors.reason}
                        />
                    )}
                    <ActionErrors errors={errors} />
                    <Button
                        type="submit"
                        variant={label === 'Approve' ? 'default' : 'outline'}
                        disabled={processing}
                        className="justify-self-start"
                    >
                        {label}
                    </Button>
                </>
            )}
        </Form>
    );
}
