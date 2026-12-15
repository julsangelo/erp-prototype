import { Form, Link } from '@inertiajs/react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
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
import { useCan } from '@/lib/permissions';
import { create, index, show } from '@/routes/hr/employees';
import type { IdOption, Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

export type EmployeeRow = {
    id: number;
    employee_number: string;
    legal_name: string;
    display_name: string | null;
    work_email: string | null;
    status: 'draft' | 'active' | 'inactive';
    department: string | null;
    worksite: string | null;
    position: string | null;
};

const statuses = { draft: 'Draft', active: 'Active', inactive: 'Inactive' };

export function EmployeeStatus({ status }: { status: EmployeeRow['status'] }) {
    return (
        <Badge variant={status === 'active' ? 'secondary' : 'outline'}>
            {statuses[status]}
        </Badge>
    );
}

export default function Employees({
    employees,
    filters,
    departments,
    worksites,
}: {
    employees: Paginator<EmployeeRow>;
    filters: {
        search: string;
        status: EmployeeRow['status'] | 'all';
        department_id: number | null;
        worksite_id: number | null;
    };
    departments: IdOption[];
    worksites: IdOption[];
}) {
    const can = useCan();

    return (
        <AppLayout
            title="Employees"
            breadcrumbs={[{ label: 'Human Resources' }, { label: 'Employees' }]}
        >
            <PageHeader
                title="Employees"
                actions={
                    can('hr.employees.manage') && (
                        <Button asChild>
                            <Link href={create()}>Add employee</Link>
                        </Button>
                    )
                }
            />
            <Card>
                <CardContent className="grid gap-4">
                    <Form
                        key={JSON.stringify(filters)}
                        action={index()}
                        className="flex flex-wrap items-end gap-3"
                    >
                        <ConfigurationInput
                            name="search"
                            label="Search"
                            defaultValue={filters.search}
                            placeholder="Name, number, or work email"
                            maxLength={100}
                        />
                        <ConfigurationSelect
                            name="status"
                            label="Status"
                            value={filters.status}
                            options={{ all: 'All statuses', ...statuses }}
                        />
                        <ConfigurationSelect
                            name="department_id"
                            label="Department"
                            value={filters.department_id?.toString() ?? 'all'}
                            options={{
                                all: 'All departments',
                                ...Object.fromEntries(
                                    departments.map(({ id, name }) => [
                                        id,
                                        name,
                                    ]),
                                ),
                            }}
                        />
                        <ConfigurationSelect
                            name="worksite_id"
                            label="Worksite"
                            value={filters.worksite_id?.toString() ?? 'all'}
                            options={{
                                all: 'All worksites',
                                ...Object.fromEntries(
                                    worksites.map(({ id, name }) => [id, name]),
                                ),
                            }}
                        />
                        <Button type="submit" variant="outline">
                            Apply filters
                        </Button>
                        <Button variant="ghost" asChild>
                            <Link href={index()}>Clear</Link>
                        </Button>
                    </Form>

                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead scope="col">Employee</TableHead>
                                <TableHead scope="col">
                                    Department and position
                                </TableHead>
                                <TableHead scope="col">Worksite</TableHead>
                                <TableHead scope="col">Work email</TableHead>
                                <TableHead scope="col">Status</TableHead>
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
                                            {employee.display_name ??
                                                employee.legal_name}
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
                                        {employee.worksite ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        {employee.work_email ?? '—'}
                                    </TableCell>
                                    <TableCell>
                                        <EmployeeStatus
                                            status={employee.status}
                                        />
                                    </TableCell>
                                </TableRow>
                            ))}
                            {employees.data.length === 0 && (
                                <TableRow>
                                    <TableCell
                                        colSpan={5}
                                        className="py-8 text-center text-muted-foreground"
                                    >
                                        No employees match the current filters.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={employees}
                        noun="employees"
                        href={(page) =>
                            index.url({ query: { ...filters, page } })
                        }
                    />
                </CardContent>
            </Card>
        </AppLayout>
    );
}
