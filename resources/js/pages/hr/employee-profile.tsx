import { Link, useForm } from '@inertiajs/react';
import {
    ConfirmButton,
    FieldError,
    PageHeader,
} from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { activate, deactivate, edit, index } from '@/routes/hr/employees';
import { show as payrollDetails } from '@/routes/hr/employees/payroll-details';
import { show as privateRecords } from '@/routes/hr/employees/private';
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
}: {
    record: EmployeeRow & {
        hire_date: string | null;
        work_phone: string | null;
        classification: string | null;
    };
}) {
    const can = useCan();
    const name = employee.display_name ?? employee.legal_name;
    const details = [
        ['Legal name', employee.legal_name],
        ['Hire date', employee.hire_date],
        ['Department', employee.department],
        ['Job position', employee.position],
        ['Worksite', employee.worksite],
        ['Employment classification', employee.classification],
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
                { label: 'Employees', href: index.url() },
                { label: employee.employee_number },
            ]}
        >
            <PageHeader
                title={name}
                subtitle={employee.employee_number}
                actions={
                    <div className="flex flex-wrap gap-2">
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
            </div>
        </AppLayout>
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
