import { Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import { Card, CardContent } from '@/components/ui/card';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import AppLayout from '@/layouts/app-layout';
import { show } from '@/routes/hr/employees';
import { index } from '@/routes/hr/reporting-lines';
import { EffectiveDateFilter } from './employment-history-fields';
import { EmployeeStatus } from './employees';
import type { EmployeeRow } from './employees';

type ReportingRow = Pick<
    EmployeeRow,
    'id' | 'employee_number' | 'department' | 'position' | 'status'
> & {
    name: string;
    manager: string | null;
};

export default function ReportingLines({
    asOf,
    teamOnly,
    employees,
}: {
    asOf: string;
    teamOnly: boolean;
    employees: ReportingRow[];
}) {
    const title = teamOnly ? 'My team' : 'Reporting lines';

    return (
        <AppLayout
            title={title}
            breadcrumbs={[{ label: 'Human Resources' }, { label: title }]}
        >
            <PageHeader title={title} subtitle={teamOnly ? asOf : undefined} />
            <Card>
                <CardContent className="grid gap-4">
                    {!teamOnly && (
                        <EffectiveDateFilter action={index()} date={asOf} />
                    )}
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead scope="col">Employee</TableHead>
                                <TableHead scope="col">
                                    Department and position
                                </TableHead>
                                <TableHead scope="col">Reports to</TableHead>
                                <TableHead scope="col">Status</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {employees.map((employee) => (
                                <TableRow key={employee.id}>
                                    <TableCell>
                                        <Link
                                            href={show(employee.id, {
                                                query: { as_of: asOf },
                                            })}
                                            className="font-medium underline-offset-4 hover:underline"
                                        >
                                            {employee.name}
                                        </Link>
                                        <div className="text-xs text-muted-foreground">
                                            {employee.employee_number}
                                        </div>
                                    </TableCell>
                                    <TableCell>
                                        {employee.department ?? '—'}
                                        {employee.position && (
                                            <div className="text-xs text-muted-foreground">
                                                {employee.position}
                                            </div>
                                        )}
                                    </TableCell>
                                    <TableCell>
                                        {employee.manager ??
                                            (teamOnly ? '—' : 'Vacant')}
                                    </TableCell>
                                    <TableCell>
                                        <EmployeeStatus
                                            status={employee.status}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                            {employees.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={4}
                                        className="text-center text-muted-foreground"
                                    >
                                        No employees to show.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                </CardContent>
            </Card>
        </AppLayout>
    );
}
