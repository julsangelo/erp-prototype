import { Form, Link } from '@inertiajs/react';
import { PageHeader, PageNav } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/components/ui/collapsible';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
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
import {
    index as attendance,
    show as punchDetails,
} from '@/routes/hr/attendance';
import { decide, index } from '@/routes/hr/timekeeping';
import type { Paginator } from '@/types/inventory';

type Segment = {
    start: number;
    end: number;
    overtime: boolean;
    night: boolean;
    holiday_id: number | null;
};

export type DayInput = {
    summary: {
        credited_minutes: number;
        late_minutes: number;
        undertime_minutes: number;
        absent_minutes: number;
        unpaid_leave_minutes: number;
        segments: Segment[];
    };
    sources: { timezone: string };
    blockers: string[];
    exceptions: {
        id: number;
        reason: string;
        proposal?: {
            clock_in_at: string;
            clock_out_at: string;
            reason: string;
        };
    }[];
};

type Day = {
    id: number;
    employee_number: string;
    work_date: string;
    assigned: boolean;
    revision: number;
    input: DayInput;
    approved_at: string | null;
    overtime_decision: 'approved' | 'rejected' | null;
    overtime_reason: string | null;
    blockers: string[];
};

function DecisionForm({ day, punch }: { day: Day; punch?: number }) {
    const id =
        punch === undefined
            ? 'overtime-' + day.id
            : 'punch-' + day.id + '-' + punch;

    return (
        <Form
            action={decide(day.id)}
            options={{ preserveScroll: true }}
            className="grid gap-2"
        >
            {({ errors, processing }) => (
                <>
                    <input type="hidden" name="revision" value={day.revision} />
                    {punch !== undefined && (
                        <input type="hidden" name="punch" value={punch} />
                    )}
                    <Label htmlFor={id}>Decision reason</Label>
                    <Input id={id} name="reason" required maxLength={1000} />
                    {Object.values(errors).map((message) => (
                        <p
                            key={message}
                            role="alert"
                            className="text-sm text-destructive"
                        >
                            {message}
                        </p>
                    ))}
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="submit"
                            name="decision"
                            value="approved"
                            disabled={processing}
                        >
                            {punch === undefined
                                ? 'Approve overtime'
                                : 'Approve correction'}
                        </Button>
                        <Button
                            type="submit"
                            name="decision"
                            value="rejected"
                            variant="outline"
                            disabled={processing}
                        >
                            Reject
                        </Button>
                    </div>
                </>
            )}
        </Form>
    );
}

function DayDetail({ day }: { day: Day }) {
    const can = useCan();
    const mayDecide = day.assigned && can('hr.timekeeping.approve');
    const hasOvertime = day.input.summary.segments.some(
        (segment) => segment.overtime,
    );
    const displayTime = new Intl.DateTimeFormat(undefined, {
        timeZone: day.input.sources.timezone,
        month: 'short',
        day: 'numeric',
        hour: 'numeric',
        minute: 'numeric',
    });

    return (
        <Collapsible>
            <CollapsibleTrigger asChild>
                <Button variant="outline" size="sm">
                    Review
                </Button>
            </CollapsibleTrigger>
            <CollapsibleContent className="grid gap-4 pt-4">
                {day.input.exceptions.map((exception) => (
                    <div
                        key={exception.id + exception.reason}
                        className="grid gap-2"
                    >
                        <p>
                            {exception.reason} · Punch #{exception.id}
                        </p>
                        {can('hr.timekeeping.view') && (
                            <Link
                                className="underline"
                                href={punchDetails(exception.id)}
                            >
                                View punch
                            </Link>
                        )}
                        {exception.proposal && (
                            <div className="grid gap-1 text-sm">
                                <p>
                                    Proposed UTC punches:{' '}
                                    {exception.proposal.clock_in_at} to{' '}
                                    {exception.proposal.clock_out_at}
                                </p>
                                <p>{exception.proposal.reason}</p>
                            </div>
                        )}
                        {mayDecide &&
                            exception.reason ===
                                'Correction awaiting decision' && (
                                <DecisionForm day={day} punch={exception.id} />
                            )}
                    </div>
                ))}
                {day.input.summary.segments.length > 0 && (
                    <ul className="grid gap-1">
                        {day.input.summary.segments.map((segment) => (
                            <li key={segment.start}>
                                {displayTime.format(segment.start * 1000)} –{' '}
                                {displayTime.format(segment.end * 1000)}
                                {segment.overtime && ' · Overtime candidate'}
                                {segment.night && ' · Night'}
                                {segment.holiday_id !== null && ' · Holiday'}
                            </li>
                        ))}
                    </ul>
                )}
                {day.overtime_decision && (
                    <p>
                        Overtime {day.overtime_decision}. {day.overtime_reason}
                    </p>
                )}
                {mayDecide && day.input.blockers.length === 0 && (
                    <>
                        {!day.approved_at && (
                            <Form
                                action={decide(day.id)}
                                options={{ preserveScroll: true }}
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <input
                                            type="hidden"
                                            name="revision"
                                            value={day.revision}
                                        />
                                        <input
                                            type="hidden"
                                            name="decision"
                                            value="approve_time"
                                        />
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Approve time
                                        </Button>
                                        {Object.values(errors).map(
                                            (message) => (
                                                <p
                                                    key={message}
                                                    role="alert"
                                                    className="text-sm text-destructive"
                                                >
                                                    {message}
                                                </p>
                                            ),
                                        )}
                                    </>
                                )}
                            </Form>
                        )}
                        {hasOvertime && !day.overtime_decision && (
                            <DecisionForm day={day} />
                        )}
                    </>
                )}
            </CollapsibleContent>
        </Collapsible>
    );
}

export default function TimekeepingIndex({
    days,
    exceptions,
}: {
    days: Paginator<Day>;
    exceptions: boolean;
}) {
    const can = useCan();

    return (
        <AppLayout
            title="Timekeeping"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Timekeeping' },
            ]}
        >
            <PageHeader title="Timekeeping" />
            <Card>
                <CardHeader>
                    <CardTitle>
                        {exceptions ? 'Exceptions queue' : 'Daily records'}
                    </CardTitle>
                </CardHeader>
                <CardContent className="grid gap-4">
                    <div className="flex flex-wrap gap-2">
                        <Button
                            asChild
                            variant={exceptions ? 'outline' : 'default'}
                        >
                            <Link href={index()}>Daily records</Link>
                        </Button>
                        <Button
                            asChild
                            variant={exceptions ? 'default' : 'outline'}
                        >
                            <Link href={index({ query: { exceptions: 1 } })}>
                                Exceptions queue
                            </Link>
                        </Button>
                        {can('hr.timekeeping.view') && (
                            <Button asChild variant="outline">
                                <Link href={attendance()}>Raw attendance</Link>
                            </Button>
                        )}
                    </div>
                    <Table>
                        <TableHeader>
                            <TableRow>
                                <TableHead>Employee</TableHead>
                                <TableHead>Work date</TableHead>
                                <TableHead>Credited</TableHead>
                                <TableHead>Late</TableHead>
                                <TableHead>Undertime</TableHead>
                                <TableHead>Absent</TableHead>
                                <TableHead>Review</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            {days.data.map((day) => (
                                <TableRow key={day.id}>
                                    <TableCell>{day.employee_number}</TableCell>
                                    <TableCell>{day.work_date}</TableCell>
                                    <TableCell>
                                        {day.input.summary.credited_minutes} min
                                    </TableCell>
                                    <TableCell>
                                        {day.input.summary.late_minutes} min
                                    </TableCell>
                                    <TableCell>
                                        {day.input.summary.undertime_minutes}{' '}
                                        min
                                    </TableCell>
                                    <TableCell>
                                        {day.input.summary.absent_minutes} min
                                    </TableCell>
                                    <TableCell className="min-w-64 whitespace-normal">
                                        <div className="grid gap-2">
                                            <div className="flex flex-wrap gap-1">
                                                {day.blockers.map((blocker) => (
                                                    <Badge
                                                        key={blocker}
                                                        variant="outline"
                                                    >
                                                        {blocker}
                                                    </Badge>
                                                ))}
                                            </div>
                                            <DayDetail day={day} />
                                        </div>
                                    </TableCell>
                                </TableRow>
                            ))}
                            {days.data.length === 0 && (
                                <TableRow>
                                    <TableCell colSpan={7}>
                                        No matching daily records.
                                    </TableCell>
                                </TableRow>
                            )}
                        </TableBody>
                    </Table>
                    <PageNav
                        data={days}
                        noun="records"
                        href={(page) =>
                            index.url({
                                query: {
                                    page,
                                    exceptions: exceptions ? 1 : undefined,
                                },
                            })
                        }
                    />
                </CardContent>
            </Card>
        </AppLayout>
    );
}
