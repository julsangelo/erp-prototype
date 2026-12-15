import { Form, Link } from '@inertiajs/react';
import { FieldError, PageHeader } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { edit, show } from '@/routes/hr/employees';
import { create, store } from '@/routes/hr/employees/assignments';
import { ConfigurationSelect } from './configuration-fields';
import {
    AffectedPeriods,
    EffectiveDateFilter,
} from './employment-history-fields';
import type {
    AffectedPeriod,
    EmployeeIdentity,
} from './employment-history-fields';

const fields = {
    department_id: 'Department',
    job_position_id: 'Job position',
    worksite_id: 'Worksite',
    employment_classification_id: 'Employment classification',
    payroll_group_id: 'Payroll group',
    manager_id: 'Manager',
} as const;

type AssignmentField = keyof typeof fields;

export default function EmploymentAssignment({
    record: employee,
    asOf,
    current,
    assignmentVersion,
    options,
    affectedPeriods,
}: {
    record: EmployeeIdentity;
    asOf: string;
    current: Record<AssignmentField, number | null>;
    assignmentVersion: string;
    options: Record<AssignmentField, Record<string, string>>;
    affectedPeriods: AffectedPeriod[];
}) {
    const can = useCan();
    const profile = can('hr.employees.view')
        ? show(employee.id)
        : edit(employee.id);

    return (
        <AppLayout
            title="Record employment assignment"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: employee.name, href: profile.url },
                { label: 'Employment assignment' },
            ]}
        >
            <PageHeader
                title="Record employment assignment"
                subtitle={employee.name}
                actions={
                    <Button asChild variant="outline">
                        <Link href={profile}>Back to employee</Link>
                    </Button>
                }
            />
            <AffectedPeriods periods={affectedPeriods} />
            <Card className="max-w-3xl">
                <CardHeader>
                    <CardTitle>Assignment details</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-4">
                    <EffectiveDateFilter
                        action={create(employee.id)}
                        date={asOf}
                        label="Effective from"
                    />
                    <Form
                        key={assignmentVersion}
                        action={store(employee.id)}
                        transform={(data) => ({
                            ...Object.fromEntries(
                                Object.entries(data).map(([name, value]) => [
                                    name,
                                    value === 'unset' && name in fields
                                        ? null
                                        : value,
                                ]),
                            ),
                            effective_from: asOf,
                            assignment_version: assignmentVersion,
                        })}
                        className="grid gap-4 sm:grid-cols-2"
                    >
                        {({ errors, processing }) => (
                            <>
                                <div className="text-sm sm:col-span-2">
                                    Saving an assignment effective {asOf}.
                                    <FieldError
                                        message={errors.effective_from}
                                    />
                                </div>
                                {(Object.keys(fields) as AssignmentField[]).map(
                                    (field) => (
                                        <ConfigurationSelect
                                            key={field}
                                            name={field}
                                            label={fields[field]}
                                            options={options[field]}
                                            value={current[field]?.toString()}
                                            allowUnset
                                            unsetLabel={
                                                field === 'manager_id'
                                                    ? 'Vacant'
                                                    : undefined
                                            }
                                            error={errors[field]}
                                        />
                                    ),
                                )}
                                <div className="sm:col-span-2">
                                    <Button type="submit" disabled={processing}>
                                        Record assignment
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                </CardContent>
            </Card>
        </AppLayout>
    );
}
