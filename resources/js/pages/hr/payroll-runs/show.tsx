import { Form, Link } from '@inertiajs/react';
import { FieldError, PageHeader } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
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
import { show as compensation } from '@/routes/hr/employees/compensation';
import { show as identity } from '@/routes/hr/employees/payroll-details';
import { index as components } from '@/routes/hr/payroll-components';
import { show as group } from '@/routes/hr/payroll-groups';
import { cutoff } from '@/routes/hr/payroll-groups/periods';
import { index as statutoryRules } from '@/routes/hr/payroll-rules';
import { index, refreshInputs, show } from '@/routes/hr/payroll-runs';
import type { PayrollRun, ReadinessIssue } from './types';

export default function ShowPayrollRun({
    run,
    types,
    readiness,
    sourceCutoffRevision,
    canRefreshInputs,
    frozenSummary,
}: {
    run: PayrollRun & { reason: string | null; original_run_id: number | null };
    types: Record<string, string>;
    readiness: {
        ready: boolean;
        employee_count: number;
        issues: ReadinessIssue[];
    } | null;
    sourceCutoffRevision: string | null;
    canRefreshInputs: boolean;
    frozenSummary: { employee_count: number | null } | null;
}) {
    const title = 'Payroll run #' + run.id;
    const can = useCan();

    function issueLink(issue: ReadinessIssue) {
        switch (issue.target) {
            case 'calendar':
                return can('hr.payroll.settings.manage')
                    ? group.url(run.payroll_group_id)
                    : undefined;
            case 'cutoff':
                return can('hr.payroll.settings.manage')
                    ? cutoff.url([run.payroll_group_id, run.payroll_period_id])
                    : undefined;
            case 'components':
                return can('hr.payroll.components.manage')
                    ? components.url()
                    : undefined;
            case 'statutory_rules':
                return can('hr.payroll.rules.view')
                    ? statutoryRules.url()
                    : undefined;
            case 'compensation':
                return issue.employee_id === undefined
                    ? undefined
                    : compensation.url(issue.employee_id);
            case 'identity':
                return issue.employee_id === undefined
                    ? undefined
                    : identity.url(issue.employee_id);
        }
    }

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Payroll runs', href: index.url() },
                { label: title },
            ]}
        >
            <PageHeader
                title={title}
                actions={
                    <Badge
                        variant={
                            run.state === 'draft' ? 'outline' : 'secondary'
                        }
                    >
                        {run.state === 'draft' ? 'Draft' : 'Calculated'}
                    </Badge>
                }
            />
            <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,2fr)]">
                <Card>
                    <CardHeader>
                        <CardTitle>Run details</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid gap-3 text-sm">
                            <div>
                                <dt className="text-muted-foreground">
                                    Payroll group
                                </dt>
                                <dd>{run.group.name}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Cutoff
                                </dt>
                                <dd>
                                    {run.cutoff_start} to {run.cutoff_end}
                                </dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Pay date
                                </dt>
                                <dd>{run.pay_date}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">Type</dt>
                                <dd>{types[run.run_type]}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Revision
                                </dt>
                                <dd>{run.revision}</dd>
                            </div>
                            <div>
                                <dt className="text-muted-foreground">
                                    Source cutoff revision
                                </dt>
                                <dd className="font-mono wrap-break-word">
                                    {sourceCutoffRevision ?? 'Unavailable'}
                                </dd>
                            </div>
                            {run.original_run_id !== null && (
                                <div>
                                    <dt className="text-muted-foreground">
                                        Original run
                                    </dt>
                                    <dd>
                                        <Button
                                            asChild
                                            variant="link"
                                            className="h-auto p-0"
                                        >
                                            <Link
                                                href={show(run.original_run_id)}
                                            >
                                                Run #{run.original_run_id}
                                            </Link>
                                        </Button>
                                    </dd>
                                </div>
                            )}
                            {run.reason && (
                                <div>
                                    <dt className="text-muted-foreground">
                                        Reason
                                    </dt>
                                    <dd className="wrap-break-word">
                                        {run.reason}
                                    </dd>
                                </div>
                            )}
                        </dl>
                    </CardContent>
                </Card>
                {readiness !== null ? (
                    <Card>
                        <CardHeader>
                            <CardTitle>Draft readiness</CardTitle>
                            <CardDescription>
                                Employees in scope {readiness.employee_count}
                            </CardDescription>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            <Badge
                                className="w-fit"
                                variant={
                                    readiness.ready ? 'secondary' : 'outline'
                                }
                            >
                                {readiness.ready
                                    ? 'Input checks passed'
                                    : 'Blocked'}
                            </Badge>
                            {canRefreshInputs && (
                                <Form
                                    action={refreshInputs(run.id)}
                                    className="grid gap-2"
                                    options={{ preserveScroll: true }}
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <input
                                                type="hidden"
                                                name="revision"
                                                value={run.revision}
                                            />
                                            <Button
                                                type="submit"
                                                className="w-fit"
                                                variant="outline"
                                                disabled={processing}
                                            >
                                                Refresh draft inputs
                                            </Button>
                                            <FieldError
                                                message={errors.revision}
                                            />
                                        </>
                                    )}
                                </Form>
                            )}
                            {readiness.issues.length > 0 && (
                                <ul className="grid divide-y text-sm">
                                    {readiness.issues.map((issue) => {
                                        const href = issueLink(issue);
                                        return (
                                            <li
                                                className="py-3"
                                                key={issue.message}
                                            >
                                                {href ? (
                                                    <Link
                                                        className="underline underline-offset-4"
                                                        href={href}
                                                    >
                                                        {issue.message}
                                                    </Link>
                                                ) : (
                                                    issue.message
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                            <p className="text-sm text-muted-foreground">
                                Payroll calculation is unavailable in this
                                release.
                            </p>
                        </CardContent>
                    </Card>
                ) : (
                    <Card>
                        <CardHeader>
                            <CardTitle>Frozen calculation summary</CardTitle>
                        </CardHeader>
                        <CardContent>
                            {frozenSummary?.employee_count != null ? (
                                <p>
                                    Employees calculated{' '}
                                    {frozenSummary.employee_count}
                                </p>
                            ) : (
                                <p className="text-muted-foreground">
                                    Calculation summary unavailable.
                                </p>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
