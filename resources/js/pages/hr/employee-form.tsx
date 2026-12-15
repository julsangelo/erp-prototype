import { Form, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index, show, store, update } from '@/routes/hr/employees';
import { create as createAssignment } from '@/routes/hr/employees/assignments';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';
import { EmployeeLifecycle } from './employee-profile';
import type { EmployeeRow } from './employees';

type EmployeeFormRecord = Pick<
    EmployeeRow,
    | 'id'
    | 'employee_number'
    | 'legal_name'
    | 'display_name'
    | 'work_email'
    | 'status'
> & {
    work_phone: string | null;
    hire_date: string | null;
    user_id: number | null;
    department_id: number | null;
    worksite_id: number | null;
    job_position_id: number | null;
    employment_classification_id: number | null;
    payroll_group_id: number | null;
    pay_basis: string | null;
};

type Options = Record<string, string>;

export default function EmployeeForm({
    record: employee,
    departments,
    worksites,
    positions,
    classifications,
    payrollGroups,
    payBases,
    accounts,
    datedAssignments,
}: {
    record: EmployeeFormRecord | null;
    departments: Options;
    worksites: Options;
    positions: Options;
    classifications: Options;
    payrollGroups: Options;
    payBases: Options;
    accounts: Options;
    datedAssignments: boolean;
}) {
    const can = useCan();
    const canView = can('hr.employees.view');
    const title = employee ? 'Edit employee' : 'Add employee';
    const organizationFields = [
        { name: 'department_id', label: 'Department', options: departments },
        { name: 'job_position_id', label: 'Job position', options: positions },
        { name: 'worksite_id', label: 'Worksite', options: worksites },
        {
            name: 'employment_classification_id',
            label: 'Employment classification',
            options: classifications,
        },
        { name: 'pay_basis', label: 'Pay basis', options: payBases },
        {
            name: 'payroll_group_id',
            label: 'Payroll group',
            options: payrollGroups,
        },
    ] as const;

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Employees', href: canView ? index.url() : undefined },
                { label: title },
            ]}
        >
            <PageHeader title={title} subtitle={employee?.employee_number} />
            <Form
                key={employee?.id ?? 'new'}
                action={employee ? update(employee.id) : store()}
                transform={(data) => {
                    const optionalSelections = [
                        ...organizationFields.map(({ name }) => name),
                        'user_id',
                    ];
                    return Object.fromEntries(
                        Object.entries(data).map(([name, value]) => [
                            name,
                            optionalSelections.includes(name) &&
                            value === 'unset'
                                ? null
                                : value,
                        ]),
                    );
                }}
                className="grid max-w-4xl gap-4"
            >
                {({ errors, processing }) => (
                    <>
                        <Card>
                            <CardHeader>
                                <CardTitle>Identity and work contact</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <ConfigurationInput
                                    name="legal_name"
                                    label="Legal name"
                                    required
                                    maxLength={255}
                                    defaultValue={employee?.legal_name}
                                    error={errors.legal_name}
                                />
                                <ConfigurationInput
                                    name="display_name"
                                    label="Display name"
                                    maxLength={255}
                                    defaultValue={employee?.display_name ?? ''}
                                    error={errors.display_name}
                                />
                                <ConfigurationInput
                                    name="work_email"
                                    label="Work email"
                                    type="email"
                                    maxLength={255}
                                    defaultValue={employee?.work_email ?? ''}
                                    error={errors.work_email}
                                />
                                <ConfigurationInput
                                    name="work_phone"
                                    label="Work phone"
                                    type="tel"
                                    maxLength={50}
                                    defaultValue={employee?.work_phone ?? ''}
                                    error={errors.work_phone}
                                />
                                <ConfigurationSelect
                                    name="user_id"
                                    label="Linked workspace account"
                                    allowUnset
                                    value={employee?.user_id?.toString()}
                                    options={accounts}
                                    error={errors.user_id}
                                />
                            </CardContent>
                        </Card>
                        <Card>
                            <CardHeader>
                                <CardTitle>Employment</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4 sm:grid-cols-2">
                                <ConfigurationInput
                                    name="hire_date"
                                    label="Hire date"
                                    type="date"
                                    defaultValue={employee?.hire_date ?? ''}
                                    error={errors.hire_date}
                                />
                                {organizationFields
                                    .filter(
                                        ({ name }) =>
                                            !datedAssignments ||
                                            name === 'pay_basis',
                                    )
                                    .map(({ name, label, options }) => (
                                        <ConfigurationSelect
                                            key={name}
                                            name={name}
                                            label={label}
                                            options={options}
                                            allowUnset
                                            value={employee?.[name]?.toString()}
                                            error={errors[name]}
                                        />
                                    ))}
                                {employee && datedAssignments && (
                                    <Button
                                        variant="outline"
                                        asChild
                                        className="justify-self-start"
                                    >
                                        <Link
                                            href={createAssignment(employee.id)}
                                        >
                                            Record employment assignment
                                        </Link>
                                    </Button>
                                )}
                            </CardContent>
                        </Card>
                        <div className="flex flex-wrap gap-2">
                            <Button type="submit" disabled={processing}>
                                {employee ? 'Save changes' : 'Create draft'}
                            </Button>
                            {canView && (
                                <Button asChild variant="outline">
                                    <Link
                                        href={
                                            employee
                                                ? show(employee.id)
                                                : index()
                                        }
                                    >
                                        Cancel
                                    </Link>
                                </Button>
                            )}
                        </div>
                    </>
                )}
            </Form>
            {employee && !canView && <EmployeeLifecycle employee={employee} />}
        </AppLayout>
    );
}
