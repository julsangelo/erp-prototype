import { Form, Link, useHttp } from '@inertiajs/react';
import { useState } from 'react';
import { FieldError, PageHeader } from '@/components/inventory/shared';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index, show } from '@/routes/hr/employees';
import * as payrollRoutes from '@/routes/hr/employees/payroll-details';
import * as privateRoutes from '@/routes/hr/employees/private';
import { ConfigurationInput } from './configuration-fields';
import EmployeeDocumentChecklist from './employee-document-checklist';
import type { ChecklistDocument } from './employee-document-checklist';
import type { EmployeeRow } from './employees';

type Details = Record<string, string | null>;

type Props = {
    record: Pick<
        EmployeeRow,
        'id' | 'legal_name' | 'display_name' | 'employee_number'
    >;
    section: 'private_details' | 'payroll_details';
    labels: Record<string, string>;
    summary?: Details;
    categories?: Record<string, string>;
    documents?: ChecklistDocument[];
};

export default function EmployeeSensitiveRecord({
    record: employee,
    section,
    labels,
    summary,
    categories,
    documents,
}: Props) {
    const can = useCan();
    const canViewProfile = can('hr.employees.view');
    const isPrivate = section === 'private_details';
    const title = isPrivate ? 'Private records' : 'Payroll details';
    const canManage = can(
        isPrivate
            ? 'hr.employees.private.manage'
            : 'hr.payroll.employee_details.manage',
    );
    const routes = isPrivate ? privateRoutes : payrollRoutes;

    return (
        <AppLayout
            title={title}
            breadcrumbs={[
                { label: 'Human Resources' },
                {
                    label: 'Employees',
                    href: canViewProfile ? index.url() : undefined,
                },
                {
                    label: employee.employee_number,
                    href: canViewProfile ? show.url(employee.id) : undefined,
                },
                { label: title },
            ]}
        >
            <PageHeader
                title={title}
                subtitle={employee.display_name ?? employee.legal_name}
                actions={
                    canViewProfile && (
                        <Button variant="outline" asChild>
                            <Link href={show(employee.id)}>
                                Employee profile
                            </Link>
                        </Button>
                    )
                }
            />
            <div className="grid max-w-5xl gap-4">
                <DetailsCard
                    key={section + '-' + employee.id}
                    title={
                        isPrivate ? 'Personal details' : 'Identity and payment'
                    }
                    labels={labels}
                    summary={summary}
                    canManage={canManage}
                    revealUrl={routes.reveal.url(employee.id)}
                    updateRoute={routes.update(employee.id)}
                />
                {categories && (documents || canManage) && (
                    <EmployeeDocumentChecklist
                        key={employee.id}
                        employeeId={employee.id}
                        categories={categories}
                        documents={documents}
                        canManage={canManage}
                    />
                )}
            </div>
        </AppLayout>
    );
}

function DetailsCard({
    title,
    labels,
    summary,
    canManage,
    revealUrl,
    updateRoute,
}: {
    title: string;
    labels: Record<string, string>;
    summary?: Details;
    canManage: boolean;
    revealUrl: string;
    updateRoute: { method: 'patch'; url: string };
}) {
    const [revealed, setRevealed] = useState<Details | null>(null);
    const [editing, setEditing] = useState(false);
    const [revealError, setRevealError] = useState(false);
    const reveal = useHttp<Record<string, never>, Details>();

    async function loadValues(edit: boolean) {
        setRevealError(false);

        if (!summary || revealed) {
            setEditing(edit);
            return;
        }

        try {
            const details = await reveal.get(revealUrl);
            setRevealed(details);
            setEditing(edit);
        } catch {
            setRevealError(true);
        }
    }

    function hideValues() {
        setEditing(false);
        setRevealed(null);
    }

    const displayed = revealed ?? summary;

    return (
        <Card>
            <CardHeader>
                <CardTitle>{title}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-4">
                {editing && canManage ? (
                    <Form
                        action={updateRoute}
                        errorBag="employeeDetails"
                        onSuccess={hideValues}
                        options={{ preserveScroll: true }}
                        transform={(values) =>
                            Object.fromEntries(
                                Object.entries(values).filter(
                                    ([field, value]) =>
                                        value !== (revealed?.[field] ?? ''),
                                ),
                            )
                        }
                        className="grid gap-4"
                        autoComplete="off"
                    >
                        {({ errors, processing, isDirty }) => (
                            <>
                                {!summary && (
                                    <p className="text-sm text-muted-foreground">
                                        Enter only the values you want to
                                        update.
                                    </p>
                                )}
                                <div className="grid gap-4 sm:grid-cols-2">
                                    {Object.entries(labels).map(
                                        ([field, label]) => (
                                            <ConfigurationInput
                                                key={field}
                                                name={field}
                                                label={label}
                                                defaultValue={
                                                    revealed?.[field] ?? ''
                                                }
                                                error={errors[field]}
                                            />
                                        ),
                                    )}
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <Button disabled={processing || !isDirty}>
                                        Save details
                                    </Button>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        disabled={processing}
                                        onClick={hideValues}
                                    >
                                        Cancel
                                    </Button>
                                </div>
                            </>
                        )}
                    </Form>
                ) : (
                    <>
                        {displayed && (
                            <dl className="grid gap-4 sm:grid-cols-2">
                                {Object.entries(labels).map(
                                    ([field, label]) => (
                                        <div key={field}>
                                            <dt className="text-sm text-muted-foreground">
                                                {label}
                                            </dt>
                                            <dd className="text-sm break-words">
                                                {displayed[field] ?? '—'}
                                            </dd>
                                        </div>
                                    ),
                                )}
                            </dl>
                        )}
                        <div className="flex flex-wrap gap-2">
                            {summary && (
                                <Button
                                    variant="outline"
                                    disabled={reveal.processing}
                                    onClick={() => {
                                        if (revealed) {
                                            hideValues();
                                        } else {
                                            void loadValues(false);
                                        }
                                    }}
                                >
                                    {revealed
                                        ? 'Hide full values'
                                        : 'Reveal full values'}
                                </Button>
                            )}
                            {canManage && (
                                <Button
                                    variant="outline"
                                    disabled={reveal.processing}
                                    onClick={() => void loadValues(true)}
                                >
                                    Edit details
                                </Button>
                            )}
                        </div>
                        <FieldError
                            message={
                                revealError
                                    ? 'Could not reveal the details.'
                                    : undefined
                            }
                        />
                    </>
                )}
            </CardContent>
        </Card>
    );
}
