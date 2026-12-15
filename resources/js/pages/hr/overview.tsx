import { Link } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index as departments } from '@/routes/hr/departments';
import { index as classifications } from '@/routes/hr/employment-classifications';
import { index as holidayCalendars } from '@/routes/hr/holiday-calendars';
import { index as payrollGroups } from '@/routes/hr/payroll-groups';
import { index as positions } from '@/routes/hr/positions';
import { index as workSchedules } from '@/routes/hr/work-schedules';
import { index as worksites } from '@/routes/hr/worksites';

const directories = [
    {
        title: 'Work schedules',
        permission: 'hr.schedules.view',
        href: workSchedules,
    },
    {
        title: 'Holiday calendars',
        permission: 'hr.schedules.view',
        href: holidayCalendars,
    },
    { title: 'Worksites', permission: 'hr.worksites.view', href: worksites },
    {
        title: 'Departments',
        permission: 'hr.departments.view',
        href: departments,
    },
    {
        title: 'Job positions',
        permission: 'hr.positions.view',
        href: positions,
    },
    {
        title: 'Employment classifications',
        permission: 'hr.settings.manage',
        href: classifications,
    },
    {
        title: 'Payroll groups',
        permission: 'hr.payroll.settings.manage',
        href: payrollGroups,
    },
];

export default function HrOverview({
    companyName,
    hasActiveEmploymentClassification,
}: {
    companyName: string;
    hasActiveEmploymentClassification: boolean;
}) {
    const can = useCan();

    return (
        <AppLayout
            title="HR overview"
            breadcrumbs={[{ label: 'Human Resources' }, { label: 'Overview' }]}
        >
            <header>
                <h1 className="text-2xl font-semibold tracking-tight">
                    HR overview
                </h1>
                <p className="text-muted-foreground">{companyName}</p>
            </header>
            <div className="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                {directories
                    .filter(({ permission }) => can(permission))
                    .map(({ title, href }) => (
                        <Card key={title}>
                            <CardHeader>
                                <CardTitle>{title}</CardTitle>
                            </CardHeader>
                            <CardContent>
                                {href === classifications &&
                                    !hasActiveEmploymentClassification && (
                                        <p className="mb-2 text-sm text-muted-foreground">
                                            Add an active classification for
                                            employee assignments.
                                        </p>
                                    )}
                                <Link
                                    href={href()}
                                    className="text-sm underline underline-offset-4"
                                >
                                    View {title.toLowerCase()}
                                </Link>
                            </CardContent>
                        </Card>
                    ))}
            </div>
        </AppLayout>
    );
}
