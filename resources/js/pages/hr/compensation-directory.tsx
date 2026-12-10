import { Link } from '@inertiajs/react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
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
import { index } from '@/routes/hr/compensation';
import { show } from '@/routes/hr/employees/compensation';
import type { Paginator } from '@/types/inventory';
import type { EmployeeIdentity } from './employment-history-fields';

export default function CompensationDirectory({
    employees,
}: {
    employees: Paginator<EmployeeIdentity>;
}) {
    return (
        <AppLayout
            title="Compensation"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Compensation' },
            ]}
        >
            <PageHeader title="Compensation" />
            <Card>
                <CardContent className="grid gap-4">
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead scope="col">Employee</TableHead>
                                <TableHead scope="col">
                                    Employee number
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {employees.data.map((employee) => (
                                <TableRow key={employee.id}>
                                    <TableCell>
                                        <Link
                                            href={show(employee.id)}
                                            className="font-medium underline-offset-4 hover:underline"
                                        >
                                            {employee.name}
                                        </Link>
                                    </TableCell>
                                    <TableCell>
                                        {employee.employee_number}
                                    </TableCell>
                                </TableRow>
                            ))}
                            {employees.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={2}
                                        className="text-center text-muted-foreground"
                                    >
                                        No employees to show.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={employees}
                        noun="employees"
                        href={(page) => index.url({ query: { page } })}
                    />
                </CardContent>
            </Card>
        </AppLayout>
    );
}
