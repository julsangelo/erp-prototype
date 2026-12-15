import { Form, Link } from '@inertiajs/react';
import { FieldError, PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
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
import { show, store } from '@/routes/hr/employees/leave-balances';
import { index } from '@/routes/hr/leave-balances';
import { index as leaveTypes } from '@/routes/hr/leave-types';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type Employee = {
    id: number;
    employee_number: string;
    legal_name: string;
    display_name: string | null;
};
type Bank = {
    id: number;
    code: string;
    name: string;
    is_active: boolean;
    treatment: 'paid' | 'unpaid';
    credit_units: number;
    consumed_units: number;
    reserved_units: number;
    available_units: number;
};
const movements = {
    opening: 'Opening balance',
    adjustment: 'Adjustment',
    accrual: 'Accrual',
    reservation: 'Reservation',
    approval: 'Approval',
    cancellation: 'Cancellation',
    carryover: 'Carryover',
    expiry: 'Expiry',
};
type LedgerRow = {
    id: number;
    leave_type_id: number;
    kind: keyof typeof movements;
    effective_on: string;
    expires_on: string | null;
    quantity_units: number;
    reason: string;
};

export default function LeaveBalances({
    employees,
    selectedEmployee: employee,
    banks,
    ledger,
    search,
    today,
    transaction,
}: {
    employees: Paginator<Employee>;
    selectedEmployee: Employee | null;
    banks: Bank[];
    ledger: Paginator<LedgerRow> | null;
    search: string;
    today: string;
    transaction: string | null;
}) {
    const canManage = useCan()('hr.leave.manage');
    const adjustable = banks.filter(
        ({ is_active, treatment }) => is_active && treatment === 'paid',
    );
    const employeePage = (page: number) => ({
        query: { search, employee_page: page },
    });
    return (
        <AppLayout
            title="Leave balances"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Leave balances' },
            ]}
        >
            <PageHeader
                title="Leave balances"
                actions={
                    <Button asChild variant="outline">
                        <Link href={leaveTypes()}>Leave types</Link>
                    </Button>
                }
            />
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(16rem,1fr)_minmax(0,2fr)]">
                <Card>
                    <CardHeader>
                        <CardTitle>Employees</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <Form
                            key={search}
                            {...(employee
                                ? show.form(employee.id)
                                : index.form())}
                            className="flex gap-2"
                        >
                            <Input
                                aria-label="Search employees"
                                name="search"
                                placeholder="Name or employee number"
                                defaultValue={search}
                            />
                            <Button type="submit" variant="outline">
                                Search
                            </Button>
                        </Form>
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Name</TableHead>
                                    <TableHead>Employee no.</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {employees.data.map((person) => (
                                    <TableRow
                                        key={person.id}
                                        data-state={
                                            person.id === employee?.id
                                                ? 'selected'
                                                : undefined
                                        }
                                    >
                                        <TableCell>
                                            <Button
                                                asChild
                                                variant="link"
                                                className="h-auto p-0 text-left whitespace-normal"
                                            >
                                                <Link
                                                    href={show(
                                                        person.id,
                                                        employeePage(
                                                            employees.current_page,
                                                        ),
                                                    )}
                                                >
                                                    {person.display_name ??
                                                        person.legal_name}
                                                </Link>
                                            </Button>
                                        </TableCell>
                                        <TableCell>
                                            {person.employee_number}
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {employees.data.length === 0 && (
                                    <TableRow>
                                        <TableCell colSpan={2}>
                                            No employees found.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={employees}
                            noun="employees"
                            href={(page) =>
                                employee
                                    ? show.url(employee.id, employeePage(page))
                                    : index.url(employeePage(page))
                            }
                        />
                    </CardContent>
                </Card>
                {employee && ledger && (
                    <div className="grid min-w-0 gap-6">
                        <Card>
                            <CardHeader>
                                <CardTitle>
                                    {employee.display_name ??
                                        employee.legal_name}
                                </CardTitle>
                            </CardHeader>
                            <CardContent>
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>Leave type</TableHead>
                                            <TableHead className="text-right">
                                                Net credits
                                            </TableHead>
                                            <TableHead className="text-right">
                                                Used
                                            </TableHead>
                                            <TableHead className="text-right">
                                                Reserved
                                            </TableHead>
                                            <TableHead className="text-right">
                                                Available
                                            </TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {banks.map((bank) => (
                                            <TableRow key={bank.id}>
                                                <TableCell>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span>{bank.name}</span>
                                                        {!bank.is_active && (
                                                            <Badge variant="secondary">
                                                                Inactive
                                                            </Badge>
                                                        )}
                                                        {bank.treatment ===
                                                            'unpaid' && (
                                                            <Badge variant="outline">
                                                                Unpaid
                                                            </Badge>
                                                        )}
                                                    </div>
                                                </TableCell>
                                                {[
                                                    bank.credit_units,
                                                    bank.consumed_units,
                                                    bank.reserved_units,
                                                    bank.available_units,
                                                ].map((units, column) => (
                                                    <TableCell
                                                        key={column}
                                                        className="text-right tabular-nums"
                                                    >
                                                        {bank.treatment ===
                                                        'paid'
                                                            ? units / 2
                                                            : '—'}
                                                    </TableCell>
                                                ))}
                                            </TableRow>
                                        ))}
                                        {banks.length === 0 && (
                                            <TableRow>
                                                <TableCell colSpan={5}>
                                                    No leave types are
                                                    available.
                                                </TableCell>
                                            </TableRow>
                                        )}
                                    </TableBody>
                                </Table>
                            </CardContent>
                        </Card>
                        {canManage && transaction && adjustable.length > 0 && (
                            <BalanceForm
                                employeeId={employee.id}
                                banks={adjustable}
                                today={today}
                                transaction={transaction}
                            />
                        )}
                        <Card>
                            <CardHeader>
                                <CardTitle>Balance ledger</CardTitle>
                            </CardHeader>
                            <CardContent className="grid gap-4">
                                <Table>
                                    <TableHeader>
                                        <TableRow>
                                            <TableHead>
                                                Effective date
                                            </TableHead>
                                            <TableHead>Leave type</TableHead>
                                            <TableHead>Entry</TableHead>
                                            <TableHead className="text-right">
                                                Days
                                            </TableHead>
                                            <TableHead>Reason</TableHead>
                                        </TableRow>
                                    </TableHeader>
                                    <TableBody>
                                        {ledger.data.map((entry) => (
                                            <TableRow key={entry.id}>
                                                <TableCell>
                                                    {entry.effective_on}
                                                </TableCell>
                                                <TableCell>
                                                    {
                                                        banks.find(
                                                            ({ id }) =>
                                                                id ===
                                                                entry.leave_type_id,
                                                        )?.code
                                                    }
                                                </TableCell>
                                                <TableCell>
                                                    {movements[entry.kind]}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">
                                                    {entry.quantity_units / 2}
                                                </TableCell>
                                                <TableCell className="min-w-40 whitespace-normal">
                                                    {entry.reason}
                                                    {entry.expires_on && (
                                                        <div className="text-sm text-muted-foreground">
                                                            Expires{' '}
                                                            {entry.expires_on}
                                                        </div>
                                                    )}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                        {ledger.data.length === 0 && (
                                            <TableRow>
                                                <TableCell colSpan={5}>
                                                    No balance entries yet.
                                                </TableCell>
                                            </TableRow>
                                        )}
                                    </TableBody>
                                </Table>
                                <PageNav
                                    data={ledger}
                                    noun="entries"
                                    href={(page) =>
                                        show.url(employee.id, {
                                            query: {
                                                search,
                                                employee_page:
                                                    employees.current_page,
                                                ledger_page: page,
                                            },
                                        })
                                    }
                                />
                            </CardContent>
                        </Card>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

function BalanceForm({
    employeeId,
    banks,
    today,
    transaction,
}: {
    employeeId: number;
    banks: Bank[];
    today: string;
    transaction: string;
}) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>Record balance entry</CardTitle>
            </CardHeader>
            <CardContent>
                <Form
                    key={employeeId}
                    {...store.form(employeeId)}
                    className="grid gap-4"
                    options={{ preserveScroll: true }}
                    resetOnSuccess
                >
                    {({ processing, errors }) => (
                        <>
                            <input
                                type="hidden"
                                name="transaction"
                                value={transaction}
                            />
                            <div className="grid gap-4 sm:grid-cols-2">
                                <ConfigurationSelect
                                    name="leave_type"
                                    label="Leave type"
                                    options={Object.fromEntries(
                                        banks.map(({ id, name, code }) => [
                                            id,
                                            code + ' · ' + name,
                                        ]),
                                    )}
                                    error={errors.leave_type}
                                />
                                <ConfigurationSelect
                                    name="kind"
                                    label="Entry type"
                                    value="adjustment"
                                    options={{
                                        adjustment: 'Adjustment',
                                        opening: 'Opening balance',
                                    }}
                                    error={errors.kind}
                                />
                                <ConfigurationInput
                                    name="days"
                                    label="Days"
                                    type="number"
                                    step={0.5}
                                    min={-10000}
                                    max={10000}
                                    required
                                    error={errors.days}
                                />
                                <ConfigurationInput
                                    name="effective_on"
                                    label="As-of date"
                                    type="date"
                                    defaultValue={today}
                                    max={today}
                                    required
                                    error={errors.effective_on}
                                />
                            </div>
                            <ConfigurationInput
                                name="reason"
                                label="Reason"
                                maxLength={1000}
                                required
                                error={errors.reason}
                            />
                            <FieldError
                                message={errors.transaction ?? errors.policy}
                            />
                            <p className="text-sm text-muted-foreground">
                                Use a negative quantity to reduce an available
                                balance. An opening balance must be the first
                                entry for a leave type.
                            </p>
                            <Button
                                className="justify-self-start"
                                disabled={processing}
                            >
                                Record entry
                            </Button>
                        </>
                    )}
                </Form>
            </CardContent>
        </Card>
    );
}
