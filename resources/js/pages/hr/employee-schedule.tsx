import { Form, Link } from '@inertiajs/react';
import { useState } from 'react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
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
import { show, store, update } from '@/routes/hr/employees/schedule';
import {
    index as shiftsIndex,
    show as shiftDetails,
} from '@/routes/hr/work-schedules';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type Shift = { id: number; name: string; code: string };
type Assignment = {
    id: number;
    effective_from: string;
    effective_until: string | null;
    shift: Shift & { is_active: boolean };
};

export default function EmployeeSchedule({
    record: employee,
    assignments,
    shifts,
}: {
    record: { id: number; number: string; name: string };
    assignments: Paginator<Assignment>;
    shifts: Shift[];
}) {
    const canManage = useCan()('hr.schedules.manage');
    const [selected, setSelected] = useState<number | 'new'>('new');
    const assignment = assignments.data.find(({ id }) => id === selected);

    return (
        <AppLayout
            title="Employee schedule"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Work schedules', href: shiftsIndex.url() },
                { label: employee.number },
            ]}
        >
            <PageHeader
                title={employee.name}
                subtitle={'Schedule assignments · ' + employee.number}
                actions={
                    <Button variant="outline" asChild>
                        <Link href={shiftsIndex()}>Back to work schedules</Link>
                    </Button>
                }
            />
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Card>
                    <CardHeader>
                        <CardTitle>Assignment history</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Shift</TableHead>
                                    <TableHead>Effective from</TableHead>
                                    <TableHead>First unassigned date</TableHead>
                                    {canManage && (
                                        <TableHead>
                                            <span className="sr-only">
                                                Edit end date
                                            </span>
                                        </TableHead>
                                    )}
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {assignments.data.map((row) => (
                                    <TableRow
                                        key={row.id}
                                        data-state={
                                            selected === row.id
                                                ? 'selected'
                                                : undefined
                                        }
                                    >
                                        <TableCell>
                                            <Button
                                                variant="link"
                                                className="h-auto p-0"
                                                asChild
                                            >
                                                <Link
                                                    href={shiftDetails(
                                                        row.shift.id,
                                                    )}
                                                >
                                                    {row.shift.code} ·{' '}
                                                    {row.shift.name}
                                                </Link>
                                            </Button>
                                            {!row.shift.is_active && (
                                                <Badge
                                                    variant="secondary"
                                                    className="ml-2"
                                                >
                                                    Inactive shift
                                                </Badge>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            {row.effective_from}
                                        </TableCell>
                                        <TableCell>
                                            {row.effective_until ??
                                                'Open-ended'}
                                        </TableCell>
                                        {canManage && (
                                            <TableCell className="text-right">
                                                <Button
                                                    variant="ghost"
                                                    onClick={() =>
                                                        setSelected(row.id)
                                                    }
                                                    aria-label={
                                                        'Edit end date for assignment from ' +
                                                        row.effective_from
                                                    }
                                                >
                                                    Edit end date
                                                </Button>
                                            </TableCell>
                                        )}
                                    </TableRow>
                                ))}
                                {!assignments.data.length && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={canManage ? 4 : 3}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No schedule assignments.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={assignments}
                            noun="assignments"
                            href={(page) =>
                                show.url(employee.id, { query: { page } })
                            }
                        />
                    </CardContent>
                </Card>
                {canManage && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {assignment
                                    ? 'Edit assignment end date'
                                    : 'Assign work shift'}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            <p className="text-sm text-muted-foreground">
                                Dates follow the shift’s work-date attribution.
                                An assignment ends before its first unassigned
                                date.
                            </p>
                            {assignment ? (
                                <>
                                    <Form
                                        key={assignment.id}
                                        className="grid gap-4"
                                        action={update({
                                            employeeRecord: employee.id,
                                            scheduleAssignment: assignment.id,
                                        })}
                                        onSuccess={() => setSelected('new')}
                                    >
                                        {({ errors, processing }) => (
                                            <>
                                                <ConfigurationInput
                                                    name="effective_until"
                                                    label="First unassigned date"
                                                    type="date"
                                                    min={
                                                        assignment.effective_from
                                                    }
                                                    defaultValue={
                                                        assignment.effective_until ??
                                                        ''
                                                    }
                                                    error={
                                                        errors.effective_until
                                                    }
                                                    required
                                                />
                                                <Button
                                                    className="justify-self-start"
                                                    type="submit"
                                                    disabled={processing}
                                                >
                                                    Save end date
                                                </Button>
                                            </>
                                        )}
                                    </Form>
                                    <Button
                                        className="justify-self-start"
                                        variant="outline"
                                        onClick={() => setSelected('new')}
                                    >
                                        Cancel
                                    </Button>
                                </>
                            ) : shifts.length ? (
                                <Form
                                    className="grid gap-4"
                                    action={store(employee.id)}
                                    resetOnSuccess
                                >
                                    {({ errors, processing }) => (
                                        <>
                                            <ConfigurationSelect
                                                name="work_shift_id"
                                                label="Shift"
                                                options={Object.fromEntries(
                                                    shifts.map((shift) => [
                                                        shift.id,
                                                        shift.code +
                                                            ' · ' +
                                                            shift.name,
                                                    ]),
                                                )}
                                                error={errors.work_shift_id}
                                            />
                                            <ConfigurationInput
                                                name="effective_from"
                                                label="Effective from"
                                                type="date"
                                                error={errors.effective_from}
                                                required
                                            />
                                            <ConfigurationInput
                                                name="effective_until"
                                                label="First unassigned date (optional)"
                                                type="date"
                                                error={errors.effective_until}
                                            />
                                            <Button
                                                className="justify-self-start"
                                                type="submit"
                                                disabled={processing}
                                            >
                                                Save assignment
                                            </Button>
                                        </>
                                    )}
                                </Form>
                            ) : (
                                <p className="text-sm text-muted-foreground">
                                    Configure an active work shift before
                                    assigning one.
                                </p>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
