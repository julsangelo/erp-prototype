import { Form, Link } from '@inertiajs/react';
import { PageHeader } from '@/components/inventory/shared';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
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
import { correct, index } from '@/routes/hr/attendance';

type Punch = {
    id: number;
    work_date: string;
    clock_in_at: string;
    clock_out_at: string | null;
    source_line: number;
    source: {
        employee_no: string;
        work_date: string;
        clock_in: string;
        clock_out: string;
    };
    exception: 'missing_clock_out' | null;
};

type Correction = {
    id: number;
    clock_in_at: string;
    clock_out_at: string;
    reason: string;
    decision: 'approved' | 'rejected' | null;
    decision_reason: string | null;
    adjustment_period_id: number | null;
    actor_id: number;
    created_at: string;
};

export default function AttendanceRecord({
    punch,
    batch,
    corrections,
}: {
    punch: Punch;
    batch: {
        source_name: string;
        timezone: string;
        actor_id: number;
        confirmed_at: string;
        fingerprint: string;
    };
    corrections: Correction[];
}) {
    const can = useCan();
    const details = [
        ['Employee no.', punch.source.employee_no],
        ['Work date', punch.work_date],
        ['Original clock-in', punch.source.clock_in],
        [
            'Original clock-out',
            punch.source.clock_out.trim() ? punch.source.clock_out : 'Missing',
        ],
        ['Clock-in (UTC)', punch.clock_in_at],
        ['Clock-out (UTC)', punch.clock_out_at ?? 'Missing'],
        ['Source file', batch.source_name],
        ['CSV line', punch.source_line],
        ['Import timezone', batch.timezone],
        ['Imported by user', batch.actor_id],
        ['Imported at', batch.confirmed_at],
        ['File fingerprint', batch.fingerprint],
    ];

    return (
        <AppLayout
            title="Attendance punch"
            breadcrumbs={[
                { label: 'Human Resources' },
                { label: 'Attendance' },
                { label: 'Punch' },
            ]}
        >
            <PageHeader title="Attendance punch" />
            <Button asChild variant="outline" className="w-fit">
                <Link href={index()}>Attendance records</Link>
            </Button>
            <div className="grid items-start gap-6 xl:grid-cols-[minmax(0,2fr)_minmax(20rem,1fr)]">
                <Card>
                    <CardHeader>
                        <CardTitle>Source punches</CardTitle>
                    </CardHeader>
                    <CardContent className="grid gap-4">
                        {punch.exception && (
                            <Badge variant="outline">
                                {corrections.length
                                    ? 'Missing clock-out resolved'
                                    : 'Missing clock-out · unresolved'}
                            </Badge>
                        )}
                        <dl className="grid gap-4 sm:grid-cols-2">
                            {details.map(([label, value]) => (
                                <div key={label}>
                                    <dt className="text-sm text-muted-foreground">
                                        {label}
                                    </dt>
                                    <dd className="break-all whitespace-pre-wrap">
                                        {value}
                                    </dd>
                                </div>
                            ))}
                        </dl>
                    </CardContent>
                </Card>
                {can('hr.timekeeping.manage') && (
                    <Card>
                        <CardHeader>
                            <CardTitle>Record a correction</CardTitle>
                        </CardHeader>
                        <CardContent>
                            <Form
                                action={correct(punch.id)}
                                resetOnSuccess
                                className="grid gap-3"
                            >
                                {({ errors, processing }) => (
                                    <>
                                        <p className="text-sm text-muted-foreground">
                                            Enter both timestamps with offsets
                                            or use {batch.timezone}. The
                                            correction will be recorded
                                            alongside the original punches.
                                        </p>
                                        <Label htmlFor="correct-clock-in">
                                            Corrected clock-in
                                        </Label>
                                        <Input
                                            id="correct-clock-in"
                                            name="clock_in"
                                            defaultValue={punch.source.clock_in.trim()}
                                            maxLength={32}
                                            required
                                        />
                                        <Label htmlFor="correct-clock-out">
                                            Corrected clock-out
                                        </Label>
                                        <Input
                                            id="correct-clock-out"
                                            name="clock_out"
                                            defaultValue={punch.source.clock_out.trim()}
                                            maxLength={32}
                                            required
                                        />
                                        <Label htmlFor="correct-reason">
                                            Reason
                                        </Label>
                                        <Input
                                            id="correct-reason"
                                            name="reason"
                                            maxLength={1000}
                                            required
                                        />
                                        {Object.entries(errors).map(
                                            ([field, error]) => (
                                                <p
                                                    key={field}
                                                    role="alert"
                                                    className="text-sm text-destructive"
                                                >
                                                    {error}
                                                </p>
                                            ),
                                        )}
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            Save correction
                                        </Button>
                                    </>
                                )}
                            </Form>
                        </CardContent>
                    </Card>
                )}
            </div>
            <Card>
                <CardHeader>
                    <CardTitle>Correction history</CardTitle>
                </CardHeader>
                <CardContent>
                    {corrections.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            No corrections recorded.
                        </p>
                    ) : (
                        <Table>
                            <TableHeader>
                                <TableRow>
                                    <TableHead>Clock-in (UTC)</TableHead>
                                    <TableHead>Clock-out (UTC)</TableHead>
                                    <TableHead>Reason</TableHead>
                                    <TableHead>Review status</TableHead>
                                    <TableHead>User</TableHead>
                                    <TableHead>Recorded at</TableHead>
                                </TableRow>
                            </TableHeader>
                            <TableBody>
                                {corrections.map((correction) => (
                                    <TableRow key={correction.id}>
                                        <TableCell>
                                            {correction.clock_in_at}
                                        </TableCell>
                                        <TableCell>
                                            {correction.clock_out_at}
                                        </TableCell>
                                        <TableCell className="min-w-48 whitespace-normal">
                                            {correction.reason}
                                        </TableCell>
                                        <TableCell>
                                            {correction.adjustment_period_id
                                                ? 'Supplemental adjustment'
                                                : (correction.decision ??
                                                  'Pending review')}
                                            {correction.decision_reason && (
                                                <p>
                                                    {correction.decision_reason}
                                                </p>
                                            )}
                                        </TableCell>
                                        <TableCell>
                                            {correction.actor_id}
                                        </TableCell>
                                        <TableCell>
                                            {correction.created_at}
                                        </TableCell>
                                    </TableRow>
                                ))}
                            </TableBody>
                        </Table>
                    )}
                </CardContent>
            </Card>
        </AppLayout>
    );
}
