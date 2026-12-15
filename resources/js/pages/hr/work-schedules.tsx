import { Form, Link } from '@inertiajs/react';
import { useRef, useState } from 'react';
import { FieldError, PageHeader, PageNav } from '@/components/inventory/shared';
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
import { show as employeeSchedule } from '@/routes/hr/employees/schedule';
import { index as holidays } from '@/routes/hr/holiday-calendars';
import { index, show, status, store, update } from '@/routes/hr/work-schedules';
import type { Paginator } from '@/types/inventory';
import {
    ConfigurationInput,
    ConfigurationSelect,
} from './configuration-fields';

type ShiftRow = {
    id: number;
    name: string;
    code: string;
    timezone: string;
    starts_at: string;
    ends_at: string;
    ends_next_day: boolean;
    is_active: boolean;
};

type ShiftBreak = { offset: number; minutes: number; paid: boolean };
type Shift = ShiftRow & {
    work_date_attribution: string;
    holiday_rest_day: string;
    working_days: number[];
    breaks: ShiftBreak[];
};

type Employee = {
    id: number;
    employee_number: string;
    legal_name: string;
    display_name: string | null;
};

const weekdays = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const attribution = { start: 'Start date', end: 'End date' };
const endDays = { '0': 'Same date', '1': 'Next date' };
const payOptions = { '0': 'Unpaid', '1': 'Paid' };

export default function WorkSchedules({
    shifts,
    shift,
    shiftInUse,
    holidayRestDayOptions,
    employeeSearch,
    employees,
}: {
    shifts: Paginator<ShiftRow>;
    shift: Shift | null;
    shiftInUse: boolean;
    holidayRestDayOptions: Record<string, string>;
    employeeSearch: string;
    employees: Paginator<Employee>;
}) {
    const canManage = useCan()('hr.schedules.manage');
    const [adding, setAdding] = useState(false);
    const pageRoute = (query: Record<string, number | string>) =>
        shift ? show.url(shift.id, { query }) : index.url({ query });

    return (
        <AppLayout
            title="Work schedules"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Work schedules' },
            ]}
        >
            <PageHeader
                title="Work schedules"
                actions={
                    <div className="flex flex-wrap gap-2">
                        <Button variant="outline" asChild>
                            <Link href={holidays()}>Holiday calendars</Link>
                        </Button>
                        {canManage && (
                            <Button onClick={() => setAdding(true)}>
                                Add shift
                            </Button>
                        )}
                    </div>
                }
            />
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,3fr)_minmax(0,2fr)]">
                <Card>
                    <CardHeader>
                        <CardTitle>Shift definitions</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Shift</TableHead>
                                    <TableHead>Local hours</TableHead>
                                    <TableHead>Status</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {shifts.data.map((row) => (
                                    <TableRow
                                        key={row.id}
                                        data-state={
                                            shift?.id === row.id && !adding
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
                                                    href={show(row.id, {
                                                        query: {
                                                            page: shifts.current_page,
                                                            search: employeeSearch,
                                                            employee_page:
                                                                employees.current_page,
                                                        },
                                                    })}
                                                    onClick={() =>
                                                        setAdding(false)
                                                    }
                                                >
                                                    {row.name}
                                                </Link>
                                            </Button>
                                            <div className="text-xs text-muted-foreground">
                                                {row.code}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            {row.starts_at}–{row.ends_at}
                                            {row.ends_next_day
                                                ? ' next day'
                                                : ''}
                                            <div className="text-xs text-muted-foreground">
                                                {row.timezone}
                                            </div>
                                        </TableCell>
                                        <TableCell>
                                            <Badge
                                                variant={
                                                    row.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {row.is_active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </TableCell>
                                    </TableRow>
                                ))}
                                {!shifts.data.length && (
                                    <TableRow>
                                        <TableCell
                                            colSpan={3}
                                            className="py-6 text-center text-muted-foreground"
                                        >
                                            No shifts configured.
                                        </TableCell>
                                    </TableRow>
                                )}
                            </TableBody>
                        </Table>
                        <PageNav
                            data={shifts}
                            noun="shifts"
                            href={(page) =>
                                pageRoute({
                                    page,
                                    search: employeeSearch,
                                    employee_page: employees.current_page,
                                })
                            }
                        />
                    </CardContent>
                </Card>
                {(adding || shift) && (
                    <Card>
                        <CardHeader>
                            <CardTitle>
                                {adding ? 'Add shift' : shift?.name}
                            </CardTitle>
                        </CardHeader>
                        <CardContent className="grid gap-4">
                            {canManage && (adding || (shift && !shiftInUse)) ? (
                                <ShiftForm
                                    key={adding ? 'new' : shift?.id}
                                    shift={adding ? null : shift}
                                    holidayRestDayOptions={
                                        holidayRestDayOptions
                                    }
                                    onSaved={() => setAdding(false)}
                                />
                            ) : (
                                shift && (
                                    <ShiftDetails
                                        shift={shift}
                                        holidayRestDayOptions={
                                            holidayRestDayOptions
                                        }
                                    />
                                )
                            )}
                            {canManage && shift && !adding && (
                                <Form
                                    action={status(shift.id)}
                                    transform={() => ({
                                        is_active: !shift.is_active,
                                    })}
                                >
                                    {({ processing }) => (
                                        <Button
                                            variant="outline"
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {shift.is_active
                                                ? 'Deactivate shift'
                                                : 'Reactivate shift'}
                                        </Button>
                                    )}
                                </Form>
                            )}
                            {adding && (
                                <Button
                                    variant="outline"
                                    className="justify-self-start"
                                    onClick={() => setAdding(false)}
                                >
                                    Cancel
                                </Button>
                            )}
                            {canManage && shift && shiftInUse && !adding && (
                                <p className="text-sm text-muted-foreground">
                                    This shift has assignment history. Create a
                                    new shift for changes to the definition.
                                </p>
                            )}
                        </CardContent>
                    </Card>
                )}
            </div>
            <Card>
                <CardHeader>
                    <CardTitle>Employee assignments</CardTitle>
                </CardHeader>
                <CardContent className="grid gap-4">
                    <Form
                        action={index()}
                        className="flex flex-wrap items-end gap-2"
                    >
                        <ConfigurationInput
                            name="search"
                            label="Find employee"
                            placeholder="Name or employee number"
                            defaultValue={employeeSearch}
                            maxLength={100}
                        />
                        <Button type="submit" variant="outline">
                            Search
                        </Button>
                    </Form>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Employee</TableHead>
                                <TableHead>Employee number</TableHead>
                                <TableHead>
                                    <span className="sr-only">Schedule</span>
                                </TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {employees.data.map((employee) => (
                                <TableRow key={employee.id}>
                                    <TableCell>
                                        {employee.display_name ??
                                            employee.legal_name}
                                    </TableCell>
                                    <TableCell>
                                        {employee.employee_number}
                                    </TableCell>
                                    <TableCell className="text-right">
                                        <Button variant="ghost" asChild>
                                            <Link
                                                href={employeeSchedule(
                                                    employee.id,
                                                )}
                                            >
                                                Schedule
                                            </Link>
                                        </Button>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {!employees.data.length && (
                                <TableRow>
                                    <TableCell
                                        colSpan={3}
                                        className="py-6 text-center text-muted-foreground"
                                    >
                                        No employees found.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={employees}
                        noun="employees"
                        href={(employee_page) =>
                            pageRoute({
                                page: shifts.current_page,
                                search: employeeSearch,
                                employee_page,
                            })
                        }
                    />
                </CardContent>
            </Card>
        </AppLayout>
    );
}

function ShiftDetails({
    shift,
    holidayRestDayOptions,
}: {
    shift: Shift;
    holidayRestDayOptions: Record<string, string>;
}) {
    return (
        <dl className="grid grid-cols-[auto_1fr] gap-x-4 gap-y-2 text-sm">
            <dt className="font-medium">Local hours</dt>
            <dd>
                {shift.starts_at}–{shift.ends_at}
                {shift.ends_next_day ? ' next day' : ''} ({shift.timezone})
            </dd>
            <dt className="font-medium">Work date</dt>
            <dd>
                {
                    attribution[
                        shift.work_date_attribution as keyof typeof attribution
                    ]
                }
            </dd>
            <dt className="font-medium">Holiday on rest day</dt>
            <dd>{holidayRestDayOptions[shift.holiday_rest_day]}</dd>
            <dt className="font-medium">Working days</dt>
            <dd>
                {shift.working_days.map((day) => weekdays[day - 1]).join(', ')}
            </dd>
            <dt className="font-medium">Rest days</dt>
            <dd>
                {weekdays
                    .filter(
                        (_, index) => !shift.working_days.includes(index + 1),
                    )
                    .join(', ') || 'None'}
            </dd>
            <dt className="font-medium">Breaks</dt>
            <dd>
                {shift.breaks.length ? (
                    <ul className="grid gap-1">
                        {shift.breaks.map((entry) => (
                            <li key={entry.offset}>
                                {entry.minutes} min{' '}
                                {entry.paid ? 'paid' : 'unpaid'} at +
                                {entry.offset} min
                            </li>
                        ))}
                    </ul>
                ) : (
                    'None'
                )}
            </dd>
        </dl>
    );
}

function ShiftForm({
    shift,
    holidayRestDayOptions,
    onSaved,
}: {
    shift: Shift | null;
    holidayRestDayOptions: Record<string, string>;
    onSaved: () => void;
}) {
    const [days, setDays] = useState(shift?.working_days ?? [1, 2, 3, 4, 5]);
    const [breaks, setBreaks] = useState(
        () => shift?.breaks.map((entry, id) => ({ id, entry })) ?? [],
    );
    const nextBreakId = useRef(breaks.length);

    function addBreak() {
        const id = nextBreakId.current++;
        setBreaks((current) => [
            ...current,
            { id, entry: { offset: 0, minutes: 15, paid: false } },
        ]);
    }

    return (
        <Form
            className="grid gap-4"
            action={shift ? update(shift.id) : store()}
            transform={(data) => ({
                ...data,
                working_days: days,
                breaks: data.breaks ?? [],
            })}
            onSuccess={onSaved}
        >
            {({ errors, processing }) => (
                <>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <ConfigurationInput
                            name="code"
                            label="Code"
                            defaultValue={shift?.code}
                            maxLength={20}
                            error={errors.code}
                            required
                        />
                        <ConfigurationInput
                            name="name"
                            label="Name"
                            defaultValue={shift?.name}
                            error={errors.name}
                            required
                        />
                        <ConfigurationInput
                            name="starts_at"
                            label="Local start"
                            type="time"
                            defaultValue={shift?.starts_at}
                            error={errors.starts_at}
                            required
                        />
                        <ConfigurationInput
                            name="ends_at"
                            label="Local end"
                            type="time"
                            defaultValue={shift?.ends_at}
                            error={errors.ends_at}
                            required
                        />
                        <ConfigurationSelect
                            name="ends_next_day"
                            label="End day"
                            options={endDays}
                            value={shift?.ends_next_day ? '1' : '0'}
                            error={errors.ends_next_day}
                        />
                        <ConfigurationInput
                            name="timezone"
                            label="IANA timezone"
                            defaultValue={shift?.timezone ?? 'Asia/Manila'}
                            error={errors.timezone}
                            required
                        />
                        <ConfigurationSelect
                            name="work_date_attribution"
                            label="Overnight work date"
                            options={attribution}
                            value={shift?.work_date_attribution}
                            error={errors.work_date_attribution}
                        />
                        <ConfigurationSelect
                            name="holiday_rest_day"
                            label="Holiday on a rest day"
                            options={holidayRestDayOptions}
                            value={shift?.holiday_rest_day}
                            error={errors.holiday_rest_day}
                        />
                    </div>
                    <fieldset className="grid gap-2">
                        <legend className="mb-2 text-sm font-medium">
                            Working days on the attributed work date
                        </legend>
                        <div className="flex flex-wrap gap-2">
                            {weekdays.map((label, index) => {
                                const day = index + 1;
                                const selected = days.includes(day);
                                return (
                                    <Button
                                        key={day}
                                        type="button"
                                        size="sm"
                                        variant={
                                            selected ? 'default' : 'outline'
                                        }
                                        aria-pressed={selected}
                                        onClick={() =>
                                            setDays(
                                                selected
                                                    ? days.filter(
                                                          (value) =>
                                                              value !== day,
                                                      )
                                                    : [...days, day],
                                            )
                                        }
                                    >
                                        {label}
                                    </Button>
                                );
                            })}
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Unselected days are rest days.
                        </p>
                        <FieldError message={errors.working_days} />
                    </fieldset>
                    <fieldset className="grid gap-3">
                        <legend className="mb-2 text-sm font-medium">
                            Breaks
                        </legend>
                        <p className="text-xs text-muted-foreground">
                            Enter each break start in minutes after the local
                            shift start.
                        </p>
                        {breaks.map(({ id, entry }, index) => (
                            <div
                                key={id}
                                className="grid gap-3 rounded-md border p-3 sm:grid-cols-2"
                            >
                                <ConfigurationInput
                                    name={'breaks[' + index + '][offset]'}
                                    label="Start offset"
                                    type="number"
                                    min={0}
                                    max={1439}
                                    defaultValue={entry.offset}
                                    error={
                                        errors['breaks.' + index + '.offset']
                                    }
                                    required
                                />
                                <ConfigurationInput
                                    name={'breaks[' + index + '][minutes]'}
                                    label="Duration in minutes"
                                    type="number"
                                    min={1}
                                    max={1439}
                                    defaultValue={entry.minutes}
                                    error={
                                        errors['breaks.' + index + '.minutes']
                                    }
                                    required
                                />
                                <ConfigurationSelect
                                    name={'breaks[' + index + '][paid]'}
                                    label="Break type"
                                    options={payOptions}
                                    value={entry.paid ? '1' : '0'}
                                    error={errors['breaks.' + index + '.paid']}
                                />
                                <Button
                                    type="button"
                                    variant="outline"
                                    className="self-end"
                                    onClick={() =>
                                        setBreaks((current) =>
                                            current.filter(
                                                (row) => row.id !== id,
                                            ),
                                        )
                                    }
                                    aria-label={'Remove break ' + (index + 1)}
                                >
                                    Remove
                                </Button>
                            </div>
                        ))}
                        <Button
                            type="button"
                            variant="outline"
                            className="justify-self-start"
                            onClick={addBreak}
                            disabled={breaks.length >= 24}
                        >
                            Add break
                        </Button>
                        <FieldError message={errors.breaks} />
                    </fieldset>
                    <FieldError message={errors.pattern} />
                    <Button
                        type="submit"
                        className="justify-self-start"
                        disabled={processing}
                    >
                        Save shift
                    </Button>
                </>
            )}
        </Form>
    );
}
