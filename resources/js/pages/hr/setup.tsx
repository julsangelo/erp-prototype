import { Link } from '@inertiajs/react';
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
import { edit as purchasingSettings } from '@/routes/purchasing/settings';

type Props = {
    companyName: string;
    defaults: { country: string; currency: string; timezone: string };
    activeDepartments: number;
};

export default function Setup({
    companyName,
    defaults,
    activeDepartments,
}: Props) {
    const can = useCan();
    const steps = [
        [
            'Company and worksites',
            'Company registered · Worksite setup pending',
        ],
        [
            'Departments',
            activeDepartments === 0
                ? 'No active departments'
                : `${activeDepartments} active`,
        ],
        ['Positions', 'Pending'],
        ['Employment and payroll groups', 'Pending'],
        ['Employees', 'Pending'],
        ['Time and leave', 'Pending'],
        ['Payroll', 'Pending'],
    ];

    return (
        <AppLayout
            title="HR setup"
            breadcrumbs={[{ label: 'Human Resources' }, { label: 'HR setup' }]}
        >
            <header>
                <h1 className="text-2xl font-semibold tracking-tight">
                    HR setup
                </h1>
                <p className="text-sm text-muted-foreground">{companyName}</p>
            </header>
            <div className="grid items-start gap-6 lg:grid-cols-[2fr_1fr]">
                <Card>
                    <CardHeader>
                        <CardTitle>Setup sequence</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Step</TableHead>
                                    <TableHead>Readiness</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {steps.map(([label, status], index) => (
                                    <TableRow key={label}>
                                        <TableCell className="font-medium whitespace-normal">
                                            {index + 1}. {label}
                                        </TableCell>
                                        <TableCell className="whitespace-normal">
                                            {status}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                        {can('purchasing.settings.manage') && (
                            <Button asChild variant="outline" className="mt-4">
                                <Link href={purchasingSettings()}>
                                    Manage departments
                                </Link>
                            </Button>
                        )}
                    </CardContent>
                </Card>
                <Card>
                    <CardHeader>
                        <CardTitle>Regional defaults</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
                            <dt>Country</dt>
                            <dd>{defaults.country}</dd>
                            <dt>Currency</dt>
                            <dd>{defaults.currency}</dd>
                            <dt>Time zone</dt>
                            <dd>{defaults.timezone}</dd>
                        </dl>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
