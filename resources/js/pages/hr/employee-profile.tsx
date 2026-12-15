import { Link, useForm } from '@inertiajs/react';
import {
    ConfirmButton,
    FieldError,
    PageHeader,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import { activate, deactivate, edit, index, show } from '@/routes/hr/employees';
import { create as createAssignment } from '@/routes/hr/employees/assignments';
import { show as compensation } from '@/routes/hr/employees/compensation';
import { show as leaveBalances } from '@/routes/hr/employees/leave-balances';
import { show as payrollDetails } from '@/routes/hr/employees/payroll-details';
import { show as privateRecords } from '@/routes/hr/employees/private';
import { show as schedule } from '@/routes/hr/employees/schedule';
import { index as myTeam } from '@/routes/hr/my-team';
import { EffectiveDateFilter } from './employment-history-fields';
import { EmployeeStatus } from './employees';
import type { EmployeeRow } from './employees';

const activationFields = [
    'worksite_id',
    'department_id',
    'job_position_id',
    'employment_classification_id',
    'hire_date',
    'pay_basis',
    'payroll_group_id',
] as const;

export function EmployeeLifecycle({
    employee,
}: {
    employee: Pick<EmployeeRow, 'id' | 'status'>;
}) {
    const form = useForm<Record<(typeof activationFields)[number], never>>();
    const active = employee.status === 'active';

    return (
        <div className="grid gap-2">
            {employee.status !== 'inactive' && (
                <ConfirmButton
                    label="Mark inactive"
                    title="Mark this employee inactive?"
                    description="Their employee record and workspace access will be retained."
                    disabled={form.processing}
                    variant="outline"
                    onConfirm={() =>
                        form.submit(deactivate(employee.id), {
                            preserveScroll: true,
                        })
                    }
                />
            )}
            {!active && (
                <Button
                    type="button"
                    size="sm"
                    className="justify-self-start"
                    disabled={form.processing}
                    onClick={() =>
                        form.submit(activate(employee.id), {
                            preserveScroll: true,
                        })
                    }
                >
                    Activate employee
                </Button>
            )}
            {activationFields.map((field) => (
                <FieldError key={field} message={form.errors[field]} />
            ))}
        </div>
    );
}

export default function EmployeeProfile({
    record: employee,
    asOf,
    manager,
    payrollGroup,
    assignments,
}: {
    record: EmployeeRow & {
        hire_date: string | null;
        work_phone: string | null;
        classification: string | null;
    };
    asOf: string;
    manager: string | null;
    payrollGroup: string | null;
    assignments: AssignmentRow[] | null;
}) {
    const can = useCan();
    const canViewAll = can('hr.employees.view');
    const name = employee.display_name ?? employee.legal_name;
    const details = [
        ['Legal name', employee.legal_name],
        ['Hire date', employee.hire_date],
        ['Employment classification', employee.classification],
        ...(canViewAll ? [['Payroll group', payrollGroup]] : []),
    ];
    const organization = [
        ['Department', employee.department],
        ['Job position', employee.position],
        ['Worksite', employee.worksite],
        ['Manager', manager ?? (canViewAll ? 'Vacant' : null)],
    ];
    const contacts = [
        ['Work email', employee.work_email],
        ['Work phone', employee.work_phone],
    ];

    return (
        <AppLayout
            title={name}
            breadcrumbs={[
                { label: 'Human Resources' },
                canViewAll
                    ? { label: 'Employees', href: index.url() }
                    : { label: 'My team', href: myTeam.url() },
                { label: employee.employee_number },
            ]}
        >
            <PageHeader
                title={name}
                subtitle={employee.employee_number}
                actions={
                    <div className="flex flex-wrap gap-2">
                        {can('hr.leave.view') && (
                            <Button variant="outline" asChild>
                                <Link href={leaveBalances(employee.id)}>
                                    Leave balances
                                </Link>
                            </Button>
                        )}
                        {can('hr.schedules.view') && (
                            <Button variant="outline" asChild>
                                <Link href={schedule(employee.id)}>
                                    Work schedule
                                </Link>
                            </Button>
                        )}
                        {(can('hr.employees.private.view') ||
                            can('hr.employees.private.manage')) && (
                            <Button variant="outline" asChild>
                                <Link href={privateRecords(employee.id)}>
                                    Private records
                                </Link>
                            </Button>
                        )}
                        {(can('hr.payroll.employee_details.view') ||
                            can('hr.payroll.employee_details.manage')) && (
                            <Button variant="outline" asChild>
                                <Link href={payrollDetails(employee.id)}>
                                    Payroll details
                                </Link>
                            </Button>
                        )}
                        {can('hr.employees.manage') && (
                            <Button variant="outline" asChild>
                                <Link href={edit(employee.id)}>
                                    Edit employee
                                </Link>
                            </Button>
                        )}
                    </div>
                }
            />
            <div className="grid items-start gap-4 lg:grid-cols-2">
                <Card>
                    <CardHeader>
                        <CardTitle>Employment</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <EmployeeStatus status={employee.status} />
                        {canViewAll && (
                            <EffectiveDateFilter
                                action={show(employee.id)}
                                date={asOf}
                            />
                        )}
                        <Details rows={details} />
                        {can('hr.employees.manage') && (
                            <EmployeeLifecycle employee={employee} />
                        )}
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>Work contact</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Details rows={contacts} />
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>Organization</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <Details rows={organization} />
                        {can('hr.employees.manage') && (
                            <Button
                                asChild
                                variant="outline"
                                className="justify-self-start"
                            >
                                <Link
                                    href={createAssignment(employee.id, {
                                        query: { as_of: asOf },
                                    })}
                                >
                                    Record employment assignment
                                </Link>
                            </Button>
                        )}
                    </CardContent>
                </Card>
                {(can('hr.payroll.compensation.view') ||
                    can('hr.payroll.compensation.manage')) && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Compensation</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <Button asChild variant="outline">
                                <Link
                                    href={compensation(employee.id, {
                                        query: { as_of: asOf },
                                    })}
                                >
                                    Open compensation
                                </Link>
                            </Button>
                        </CardContent>
                    </Card>
                )}
                {assignments !== null && (
                    <AssignmentHistory assignments={assignments} />
                )}
            </div>
        </AppLayout>
    );
}

const assignmentColumns = {
    effective_from: 'Effective from',
    department_id: 'Department',
    job_position_id: 'Position',
    worksite_id: 'Worksite',
    employment_classification_id: 'Classification',
    payroll_group_id: 'Payroll group',
    manager_id: 'Manager',
} as const;

type AssignmentColumn = keyof typeof assignmentColumns;
type AssignmentRow = { id: number } & Record<AssignmentColumn, string | null>;

function AssignmentHistory({ assignments }: { assignments: AssignmentRow[] }) {
    const columns = Object.keys(assignmentColumns) as AssignmentColumn[];

    return (
        <Card className="min-w-0 lg:col-span-2">
            <CardHeader>
                <CardTitle>Assignment history</CardTitle>
            </CardHeader>
            <CardContent>
                {assignments.length ? (
                    <Table>
                        <TableHeader>
                            <TableRow>
                                {columns.map((field) => (
                                    <TableHead key={field} scope="col">
                                        {assignmentColumns[field]}
                                    </TableHead>
                                ))}
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {assignments.map((assignment) => (
                                <TableRow key={assignment.id}>
                                    {columns.map((field) => (
                                        <TableCell key={field}>
                                            {assignment[field] ??
                                                (field === 'manager_id'
                                                    ? 'Vacant'
                                                    : '—')}
                                        </TableCell>
                                    ))}
                                </TableRow>
                            ))}
                        </TableBody>
                    </Table>
                ) : (
                    <p className="text-sm text-muted-foreground">
                        No dated assignments recorded.
                    </p>
                )}
            </CardContent>
        </Card>
    );
}

function Details({ rows }: { rows: (string | null)[][] }) {
    return (
        <dl className="grid gap-3 sm:grid-cols-2">
            {rows.map(([label, value]) => (
                <div key={label}>
                    <dt className="text-sm text-muted-foreground">{label}</dt>
                    <dd className="text-sm break-words">{value ?? '—'}</dd>
                </div>
            ))}
        </dl>
    );
}
