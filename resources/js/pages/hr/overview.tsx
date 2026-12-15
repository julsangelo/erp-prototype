import { Link } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/permissions';
import { index as departments } from '@/routes/hr/departments';
import { index as positions } from '@/routes/hr/positions';
import { index as worksites } from '@/routes/hr/worksites';

const directories = [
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
];

export default function HrOverview({ companyName }: { companyName: string }) {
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
